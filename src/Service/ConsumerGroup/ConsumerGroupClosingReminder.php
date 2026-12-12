<?php

namespace App\Service\ConsumerGroup;

use App\Entity\ConsumerGroupRound;
use App\Entity\Notification;
use App\Entity\Partner;
use App\Repository\ConsumerGroupOrderRepository;
use App\Repository\ConsumerGroupRoundRepository;
use App\Repository\PartnerRepository;
use App\Repository\UserRepository;
use App\Security\PartnerAccessPolicy;
use App\Service\AppSettings;
use App\Service\Cron\EffectLedger;
use App\Service\Notification\NotificationInbox;
use App\Service\Notification\NotificationLink;
use App\Service\Notification\NotificationPreferences;
use App\Service\Notification\NotificationTopic;
use App\Service\Push\PushSender;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Recuerda que un pedido del grupo de consumo cierra pronto, SÓLO a las familias
 * que todavía no se han apuntado.
 *
 * Es el complemento del aviso de apertura ({@see ConsumerGroupAnnouncer}): ése
 * cuenta que el pedido existe y se olvida; éste vuelve a avisar poco antes del
 * último día. Mandarlo a toda la asociación convertiría un recordatorio útil en
 * ruido para quien ya pidió, así que se descarta a cada familia con algo pedido
 * ({@see ConsumerGroupOrderRepository::orderedFamilyHeadIds()}): un pedido vacío
 * cuenta como no haber pedido.
 *
 * A QUIÉN. A cada socix activx cuya familia no ha pedido, no sólo a la cabeza:
 * cualquiera de la casa puede apuntarse y el pedido es de todxs.
 *
 * TRES VÍAS, COMO EL RESTO: bandeja siempre (es el suelo,
 * {@see NotificationInbox}); correo y móvil según la pantalla de avisos
 * ({@see NotificationTopic::CONSUMER_GROUP}). Cada envío lleva su apunte en el
 * {@see EffectLedger} con el DÍA DE CIERRE como fecha de negocio: una segunda
 * pasada del reloj no repite nada, y una familia que se apunta entre dos pasadas
 * deja de ser candidata.
 */
class ConsumerGroupClosingReminder
{
    /** Clase de efecto del correo, uno por persona y pedido. */
    public const EFFECT_EMAIL = 'consumer_group_closing_email';

    /** Clase de efecto de la copia en la bandeja, una por pedido. */
    public const EFFECT_INBOX = 'consumer_group_closing_inbox';

    /** Clase de efecto del aviso al móvil, uno por pedido. */
    public const EFFECT_PUSH = 'consumer_group_closing_push';

    public function __construct(
        private readonly ConsumerGroupRoundRepository $rounds,
        private readonly ConsumerGroupOrderRepository $orders,
        private readonly PartnerRepository $partners,
        private readonly UserRepository $users,
        private readonly NotificationInbox $inbox,
        private readonly NotificationLink $link,
        private readonly NotificationPreferences $preferences,
        private readonly PushSender $push,
        private readonly EffectLedger $ledger,
        private readonly MailerInterface $mailer,
        private readonly AppSettings $settings,
        private readonly PartnerAccessPolicy $accessPolicy,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Los pedidos abiertos cuyo último día para apuntarse es ése.
     *
     * @param \DateTimeImmutable $closeDay último día para apuntarse
     *
     * @return list<ConsumerGroupRound>
     */
    public function roundsClosingOn(\DateTimeImmutable $closeDay): array
    {
        return $this->rounds->findOpenClosingOn($closeDay);
    }

    /**
     * Las personas a quienes les falta apuntarse: socixs activxs cuya familia no
     * tiene nada pedido en la ronda.
     *
     * @param ConsumerGroupRound $round el pedido
     *
     * @return list<Partner>
     */
    public function pendingPartners(ConsumerGroupRound $round): array
    {
        $ordered = $this->orders->orderedFamilyHeadIds($round);

        return array_values(array_filter(
            $this->partners->findActiveMembers(),
            static fn (Partner $partner): bool => !isset($ordered[$partner->getFamilyHead()->getId()]),
        ));
    }

    /**
     * Manda el recordatorio de un pedido a quienes les falta apuntarse.
     *
     * @param ConsumerGroupRound $round  el pedido que cierra pronto
     * @param bool               $resend repite el correo a quien ya constaba avisadx
     *
     * @return array{inbox: int, email: int, push: int} a cuánta gente llegó por cada vía
     */
    public function notify(ConsumerGroupRound $round, bool $resend = false): array
    {
        $pending = $this->pendingPartners($round);
        if ([] === $pending) {
            return ['inbox' => 0, 'email' => 0, 'push' => 0];
        }

        return [
            'inbox' => $this->deliverInbox($round, $pending),
            'email' => $this->deliverEmail($round, $pending, $resend),
            'push' => $this->deliverPush($round, $pending),
        ];
    }

    /**
     * La copia en la bandeja, sin mirar preferencias.
     *
     * @param ConsumerGroupRound $round   el pedido
     * @param list<Partner>      $pending a quienes falta apuntarse
     *
     * @return int cuántas copias se escribieron
     */
    private function deliverInbox(ConsumerGroupRound $round, array $pending): int
    {
        $written = 0;
        $this->onceOrLog(self::EFFECT_INBOX, (string) $round->getId(), $round, function () use ($round, $pending, &$written): void {
            $written = $this->inbox->deliver(
                $this->users->findByPartners($pending),
                Notification::KIND_CONSUMER_GROUP_CLOSING,
                $this->headline($round),
                $this->body($round),
            );
        });

        return $written;
    }

    /**
     * Un correo por persona, con su propio apunte, a quien no ha silenciado el tema.
     *
     * @param ConsumerGroupRound $round   el pedido
     * @param list<Partner>      $pending a quienes falta apuntarse
     * @param bool               $resend  repite a quien ya constaba avisadx
     *
     * @return int cuántos correos salieron en esta pasada
     */
    private function deliverEmail(ConsumerGroupRound $round, array $pending, bool $resend): int
    {
        // Antes de llamar al mailer: el ledger apunta el efecto ANTES de enviar, y
        // un correo descartado en silencio constaría emitido para siempre.
        if (!$this->settings->getBool(AppSettings::EMAIL_ENABLED)) {
            return 0;
        }

        $url = $this->urls->generate('panel_consumer_group_show', ['id' => $round->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
        $preferencesUrl = $this->urls->generate('panel_notifications', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $sent = 0;
        $recipients = $this->preferences->filter($pending, NotificationTopic::CONSUMER_GROUP, NotificationTopic::CHANNEL_EMAIL);
        foreach ($recipients as $partner) {
            $address = trim((string) $partner->getEmail());
            if ('' === $address) {
                continue;
            }

            $done = $this->onceOrLog(
                self::EFFECT_EMAIL,
                $round->getId() . ':' . $partner->getId(),
                $round,
                fn () => $this->mailer->send($this->email($round, $partner, $address, $url, $preferencesUrl)),
                $address,
                $resend,
            );
            if ($done) {
                ++$sent;
            }
        }

        return $sent;
    }

    /**
     * El correo del recordatorio para una persona.
     *
     * @param ConsumerGroupRound $round          el pedido
     * @param Partner            $partner        destinataria
     * @param string             $address        su dirección
     * @param string             $url            ficha del pedido en el panel
     * @param string             $preferencesUrl pantalla de avisos
     */
    private function email(ConsumerGroupRound $round, Partner $partner, string $address, string $url, string $preferencesUrl): TemplatedEmail
    {
        return (new TemplatedEmail())
            ->to($address)
            ->subject(sprintf('Cierra pronto: %s', $round->getTitle()))
            ->htmlTemplate('email/consumer_group_closing.html.twig')
            ->textTemplate('email/consumer_group_closing.txt.twig')
            ->context([
                'partner' => $partner,
                'round' => $round,
                'url' => $url,
                'preferences_url' => $preferencesUrl,
                // Los enlaces exigen sesión: a quien no puede entrar no se le pinta
                // un botón que sólo le llevaría al login.
                'can_act' => $this->accessPolicy->canUseActionLinks($partner),
            ]);
    }

    /**
     * El aviso al móvil, en un solo lote, a quien no lo ha silenciado.
     *
     * @param ConsumerGroupRound $round   el pedido
     * @param list<Partner>      $pending a quienes falta apuntarse
     *
     * @return int a cuántas cuentas llegó
     */
    private function deliverPush(ConsumerGroupRound $round, array $pending): int
    {
        $recipients = $this->users->findByPartners($this->preferences->filter(
            $pending,
            NotificationTopic::CONSUMER_GROUP,
            NotificationTopic::CHANNEL_PUSH,
        ));
        if ([] === $recipients) {
            return 0;
        }

        $sent = 0;
        $this->onceOrLog(self::EFFECT_PUSH, (string) $round->getId(), $round, function () use ($round, $recipients, &$sent): void {
            $sent = $this->push->sendToMany(
                $recipients,
                $this->headline($round),
                $this->body($round),
                $this->link->pathForKind(Notification::KIND_CONSUMER_GROUP_CLOSING),
                'consumer_group',
            );
        });

        return $sent;
    }

    /**
     * Produce el efecto una sola vez y se traga el fallo: un correo que falla no
     * puede dejar sin aviso al resto. La fecha de negocio es la del CIERRE, no la de
     * hoy: con la de hoy, el mismo aviso se repetiría al día siguiente.
     *
     * @param string             $kind      clase de efecto
     * @param string             $reference referencia única del efecto
     * @param ConsumerGroupRound $round     el pedido, de donde sale la fecha de negocio
     * @param callable           $effect    lo que hay que hacer
     * @param string|null        $target    destino, para el registro
     * @param bool               $resend    lo produce aunque ya constara emitido
     *
     * @return bool true si el efecto se produjo en esta pasada
     */
    private function onceOrLog(string $kind, string $reference, ConsumerGroupRound $round, callable $effect, ?string $target = null, bool $resend = false): bool
    {
        try {
            return $this->ledger->once($kind, $reference, $round->getOrdersCloseAt() ?? new \DateTimeImmutable('today'), $effect, $target, $resend);
        } catch (\Throwable $e) {
            $this->logger->error('No se pudo entregar el recordatorio de cierre del grupo de consumo', [
                'round' => $round->getId(),
                'kind' => $kind,
                'reference' => $reference,
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * El titular de la bandeja y del móvil.
     *
     * @param ConsumerGroupRound $round el pedido
     */
    private function headline(ConsumerGroupRound $round): string
    {
        return sprintf('Cierra pronto: %s', $round->getTitle());
    }

    /**
     * El cuerpo corto: hasta cuándo se puede apuntar.
     *
     * @param ConsumerGroupRound $round el pedido
     */
    private function body(ConsumerGroupRound $round): string
    {
        $closes = $round->getOrdersCloseAt();

        return null === $closes
            ? 'Todavía no te has apuntado.'
            : sprintf('Todavía no te has apuntado. Puedes hacerlo hasta el %s.', $closes->format('j/n'));
    }
}
