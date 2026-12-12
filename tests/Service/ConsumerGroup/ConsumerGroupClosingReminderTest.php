<?php

namespace App\Tests\Service\ConsumerGroup;

use App\Entity\ConsumerGroupRound;
use App\Entity\Notification;
use App\Entity\Partner;
use App\Entity\User;
use App\Repository\ConsumerGroupOrderRepository;
use App\Repository\ConsumerGroupRoundRepository;
use App\Repository\PartnerRepository;
use App\Repository\UserRepository;
use App\Security\PartnerAccessPolicy;
use App\Service\AppSettings;
use App\Service\ConsumerGroup\ConsumerGroupClosingReminder;
use App\Service\Cron\EffectLedger;
use App\Service\Notification\NotificationInbox;
use App\Service\Notification\NotificationLink;
use App\Service\Notification\NotificationPreferences;
use App\Service\Notification\NotificationTopic;
use App\Service\Push\PushSender;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * El recordatorio previo al cierre de un pedido del grupo de consumo.
 *
 * Lo que se protege: que SÓLO llega a las familias sin nada pedido (la familia
 * entera cuenta como apuntada si lo hizo cualquiera de la casa), por las tres vías,
 * respetando lo silenciado, con el correo apagado sin llevarse bandeja ni móvil, y
 * sin repetirse.
 */
class ConsumerGroupClosingReminderTest extends TestCase
{
    private const CLOSE_DAY = '2026-12-18';

    /** Familia que ya pidió: cabeza y una persona más de la casa. */
    private Partner $orderedHead;
    private Partner $orderedRelative;

    /** Familia pendiente: cabeza y una persona más de la casa. */
    private Partner $pendingHead;
    private Partner $pendingRelative;

    /** Socix sin familia que no ha pedido. */
    private Partner $single;

    protected function setUp(): void
    {
        $this->orderedHead = $this->partner(1, 'Ana', 'ana@example.com');
        $this->orderedRelative = $this->partner(2, 'Luis', 'luis@example.com');
        $this->orderedHead->addRelative($this->orderedRelative);

        $this->pendingHead = $this->partner(3, 'Marta', 'marta@example.com');
        $this->pendingRelative = $this->partner(4, 'Pablo', null);
        $this->pendingHead->addRelative($this->pendingRelative);

        $this->single = $this->partner(5, 'Rosa', 'rosa@example.com');
    }

    /** Quien tiene a alguien de su casa apuntado no es candidatx, aunque no lo haya hecho ella. */
    public function testSoloSeAvisaALasFamiliasSinNadaPedido(): void
    {
        $names = array_map(
            static fn (Partner $p): string => (string) $p->getName(),
            $this->reminder()->pendingPartners($this->round()),
        );

        self::assertSame(['Marta', 'Pablo', 'Rosa'], $names);
    }

    public function testAvisaALosPendientesPorLasTresVias(): void
    {
        $sent = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(static function (TemplatedEmail $email) use (&$sent): void {
            $sent[] = $email;
        });

        $inbox = $this->createMock(NotificationInbox::class);
        $inbox->expects(self::once())->method('deliver')
            ->with(self::countOf(3), Notification::KIND_CONSUMER_GROUP_CLOSING, 'Cierra pronto: Aceite de diciembre', 'Todavía no te has apuntado. Puedes hacerlo hasta el 18/12.')
            ->willReturn(3);
        $push = $this->createMock(PushSender::class);
        $push->expects(self::once())->method('sendToMany')->willReturn(3);

        $result = $this->reminder(mailer: $mailer, inbox: $inbox, push: $push)->notify($this->round());

        // Pablo no tiene correo: son 2 correos, no 3.
        self::assertSame(['inbox' => 3, 'email' => 2, 'push' => 3], $result);
        self::assertSame('Cierra pronto: Aceite de diciembre', $sent[0]->getSubject());
        self::assertSame(['marta@example.com', 'rosa@example.com'], array_map(static fn (TemplatedEmail $e): string => $e->getTo()[0]->getAddress(), $sent));
    }

    public function testConElCorreoApagadoSiguenSaliendoLaBandejaYElMovil(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $inbox = $this->createMock(NotificationInbox::class);
        $inbox->method('deliver')->willReturn(3);
        $push = $this->createMock(PushSender::class);
        $push->method('sendToMany')->willReturn(3);

        $result = $this->reminder(mailer: $mailer, inbox: $inbox, push: $push, emailEnabled: false)->notify($this->round());

        self::assertSame(['inbox' => 3, 'email' => 0, 'push' => 3], $result);
    }

    public function testNoSeEscribeAQuienHaSilenciadoElCorreo(): void
    {
        $preferences = $this->createMock(NotificationPreferences::class);
        $preferences->method('filter')->willReturnCallback(
            static fn (array $partners, string $topic, string $channel): array => NotificationTopic::CHANNEL_EMAIL === $channel ? [] : $partners,
        );
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');

        $result = $this->reminder(mailer: $mailer, preferences: $preferences)->notify($this->round());

        self::assertSame(0, $result['email']);
    }

    /** Con todas las familias apuntadas no se toca ningún canal. */
    public function testSiYaSeHaApuntadoTodoElMundoNoSaleNada(): void
    {
        $inbox = $this->createMock(NotificationInbox::class);
        $inbox->expects(self::never())->method('deliver');
        $push = $this->createMock(PushSender::class);
        $push->expects(self::never())->method('sendToMany');

        $result = $this->reminder(inbox: $inbox, push: $push, ordered: [1, 3, 5])->notify($this->round());

        self::assertSame(['inbox' => 0, 'email' => 0, 'push' => 0], $result);
    }

    /** La fecha del apunte es la del CIERRE: con la de hoy, el aviso se repetiría al día siguiente. */
    public function testElApunteSeFechaConElDiaDeCierre(): void
    {
        $seen = [];
        $ledger = $this->createMock(EffectLedger::class);
        $ledger->method('once')->willReturnCallback(
            static function (string $kind, string $reference, \DateTimeInterface $on) use (&$seen): bool {
                $seen[] = $on->format('Y-m-d');

                return true;
            },
        );

        $this->reminder(ledger: $ledger)->notify($this->round());

        self::assertSame([self::CLOSE_DAY], array_values(array_unique($seen)));
    }

    public function testLoQueYaConstaEnviadoNoSeRepite(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $ledger = $this->createMock(EffectLedger::class);
        $ledger->method('once')->willReturn(false);

        $result = $this->reminder(mailer: $mailer, ledger: $ledger)->notify($this->round());

        self::assertSame(['inbox' => 0, 'email' => 0, 'push' => 0], $result);
    }

    /** Los pedidos que cierran ese día se piden a la consulta con el día exacto. */
    public function testBuscaLosPedidosQueCierranEseDia(): void
    {
        $day = new \DateTimeImmutable(self::CLOSE_DAY);
        $round = $this->round();
        $rounds = $this->createMock(ConsumerGroupRoundRepository::class);
        $rounds->expects(self::once())->method('findOpenClosingOn')->with($day)->willReturn([$round]);

        self::assertSame([$round], $this->reminder(rounds: $rounds)->roundsClosingOn($day));
    }

    /**
     * Una persona con id, que es lo que usa el filtro de familias pendientes.
     */
    private function partner(int $id, string $name, ?string $email): Partner
    {
        $partner = (new Partner())->setName($name);
        if (null !== $email) {
            $partner->setEmail($email);
        }
        (new \ReflectionProperty(Partner::class, 'id'))->setValue($partner, $id);

        return $partner;
    }

    /**
     * Un pedido abierto que cierra el 18 de diciembre.
     */
    private function round(): ConsumerGroupRound
    {
        return (new ConsumerGroupRound())
            ->setTitle('Aceite de diciembre')
            ->setOrdersCloseAt(new \DateTime(self::CLOSE_DAY));
    }

    /**
     * El recordatorio con todo mockeado y valores razonables: correo encendido,
     * nadie silenciado, un ledger que deja pasar todo y la familia de Ana ya apuntada.
     *
     * @param list<int> $ordered ids de las cabezas de familia con algo pedido
     */
    private function reminder(
        ?ConsumerGroupRoundRepository $rounds = null,
        ?MailerInterface $mailer = null,
        ?NotificationInbox $inbox = null,
        ?PushSender $push = null,
        ?NotificationPreferences $preferences = null,
        ?EffectLedger $ledger = null,
        bool $emailEnabled = true,
        array $ordered = [1],
    ): ConsumerGroupClosingReminder {
        $orders = $this->createMock(ConsumerGroupOrderRepository::class);
        $orders->method('orderedFamilyHeadIds')->willReturn(array_fill_keys($ordered, true));

        $partners = $this->createMock(PartnerRepository::class);
        $partners->method('findActiveMembers')->willReturn([
            $this->orderedHead, $this->orderedRelative, $this->pendingHead, $this->pendingRelative, $this->single,
        ]);

        $users = $this->createMock(UserRepository::class);
        $users->method('findByPartners')->willReturnCallback(
            static fn (array $list): array => array_map(static fn (): User => new User(), $list),
        );

        if (null === $preferences) {
            $preferences = $this->createMock(NotificationPreferences::class);
            $preferences->method('filter')->willReturnCallback(static fn (array $list): array => $list);
        }

        if (null === $ledger) {
            $ledger = $this->createMock(EffectLedger::class);
            $ledger->method('once')->willReturnCallback(
                static function (string $kind, string $reference, \DateTimeInterface $on, callable $effect): bool {
                    $effect();

                    return true;
                },
            );
        }

        $settings = $this->createMock(AppSettings::class);
        $settings->method('getBool')->willReturn($emailEnabled);

        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://csa-vega.example/panel/consumer-group/1');

        $accessPolicy = $this->createMock(PartnerAccessPolicy::class);
        $accessPolicy->method('canUseActionLinks')->willReturn(true);

        return new ConsumerGroupClosingReminder(
            $rounds ?? $this->createMock(ConsumerGroupRoundRepository::class),
            $orders,
            $partners,
            $users,
            $inbox ?? $this->createMock(NotificationInbox::class),
            $this->createMock(NotificationLink::class),
            $preferences,
            $push ?? $this->createMock(PushSender::class),
            $ledger,
            $mailer ?? $this->createMock(MailerInterface::class),
            $settings,
            $accessPolicy,
            $urls,
            $this->createMock(LoggerInterface::class),
        );
    }
}
