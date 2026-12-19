<?php

namespace App\Service\Staff;

use App\Entity\Notification;
use App\Entity\Worker;
use App\Entity\WorkerVacationAdjustment;
use App\Service\AppSettings;
use App\Service\Notification\NotificationInbox;
use App\Service\Notification\NotificationLink;
use App\Service\Notification\StaffAudience;
use App\Service\Push\PushSender;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Avisos del saldo de vacaciones: los días arrastrados que caducan el 31 de
 * marzo y los días extra que se dan a un trabajador.
 *
 * TODOS LOS CANALES. Al trabajador, bandeja, móvil y correo; a quien gestiona el
 * personal, bandeja y correo a todos con el permiso de escritura (admins
 * incluidos) y móvil a los responsables ({@see StaffAudience::responsiblesFor()}),
 * igual que {@see AbsenceNotifier}. Perder días por no enterarse es justo lo que
 * estos avisos evitan, y el trabajador no siempre abre la app.
 */
class VacationBalanceNotifier
{
    /** Quién gestiona el personal: el mismo rol que da y quita días. */
    private const ROLE_STAFF = 'ROLE_GESTION_LABORAL_EDIT';

    public function __construct(
        private readonly WorkerNotifier $workers,
        private readonly StaffAudience $staff,
        private readonly NotificationInbox $inbox,
        private readonly PushSender $push,
        private readonly NotificationLink $link,
        private readonly MailerInterface $mailer,
        private readonly AppSettings $settings,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * ¿Tiene el trabajador cuenta a la que avisar?
     *
     * @param Worker $worker El trabajador.
     *
     * @return bool
     */
    public function canReach(Worker $worker): bool
    {
        return null !== $this->workers->accountOf($worker);
    }

    /**
     * Avisa a un trabajador de que le quedan días arrastrados por gastar.
     *
     * @param Worker          $worker  A quién.
     * @param VacationBalance $balance Su saldo del año en curso.
     *
     * @return bool false si el trabajador no tiene cuenta y no hay a quién avisar.
     */
    public function carryoverPending(Worker $worker, VacationBalance $balance): bool
    {
        $pending = $balance->carryPending();
        $deadline = VacationBalanceCalculator::deadline($balance->year)->format('d/m/Y');
        $title = sprintf('Te quedan %d %s de %d por gastar', $pending, 1 === $pending ? 'día de vacaciones' : 'días de vacaciones', $balance->year - 1);
        $body = sprintf('Los días que no gastaste en %d se pierden el %s. Pide tus vacaciones antes de esa fecha.', $balance->year - 1, $deadline);

        $delivered = $this->workers->notify($worker, Notification::KIND_WORK_VACATION_BALANCE, $title, $body, 'work_vacation_balance');
        if ($delivered) {
            $this->email(
                StaffAudience::emailsOf(array_filter([$this->workers->accountOf($worker)])),
                $title,
                $body,
                'email/worker_vacation_balance',
                $this->urls->generate('work_vacations', [], UrlGeneratorInterface::ABSOLUTE_URL),
                'Ver mis vacaciones',
            );
        }

        return $delivered;
    }

    /**
     * Avisa a quien gestiona el personal de los trabajadores con días arrastrados
     * por gastar.
     *
     * @param int                                   $year  Año en que caducan.
     * @param list<array{name: string, days: int}> $owing Días pendientes por trabajador.
     *
     * @return int Cuántos avisos se han dejado en bandejas.
     */
    public function carryoverDigest(int $year, array $owing): int
    {
        if ([] === $owing) {
            return 0;
        }

        $deadline = VacationBalanceCalculator::deadline($year)->format('d/m/Y');
        $title = sprintf('%d %s con vacaciones de %d por gastar', \count($owing), 1 === \count($owing) ? 'trabajador' : 'trabajadores', $year - 1);
        $lines = [];
        foreach ($owing as ['name' => $name, 'days' => $days]) {
            $lines[] = sprintf('%s: %d %s', $name, $days, 1 === $days ? 'día' : 'días');
        }
        $body = sprintf('Caducan el %s. %s.', $deadline, implode('; ', $lines));

        $audience = $this->staff->withRole(self::ROLE_STAFF);
        $delivered = $this->inbox->deliver($audience, Notification::KIND_STAFF_VACATION_CARRYOVER, $title, $body);
        $this->email(StaffAudience::emailsOf($audience), $title, $body, 'email/staff_vacation_balance', $this->urls->generate('staff_index', [], UrlGeneratorInterface::ABSOLUTE_URL), 'Ver el personal');

        $responsibles = $this->staff->responsiblesFor(self::ROLE_STAFF);
        if ([] !== $responsibles) {
            $this->push->sendToMany($responsibles, $title, $body, $this->link->pathForKind(Notification::KIND_STAFF_VACATION_CARRYOVER), 'staff_vacation_carryover');
        }

        return $delivered;
    }

    /**
     * Avisa al trabajador de que se le han dado días extra de vacaciones.
     *
     * @param WorkerVacationAdjustment $adjustment El apunte recién guardado.
     *
     * @return bool false si el trabajador no tiene cuenta.
     */
    public function adjustmentGranted(WorkerVacationAdjustment $adjustment): bool
    {
        $days = $adjustment->getDays();
        $title = sprintf('%s %d %s de vacaciones en %d', $days >= 0 ? 'Se te suman' : 'Se te restan', abs($days), 1 === abs($days) ? 'día' : 'días', $adjustment->getYear());
        $body = sprintf('Motivo: %s.', rtrim($adjustment->getReason(), '. '));

        return $this->workers->notify($adjustment->getWorker(), Notification::KIND_WORK_VACATION_BALANCE, $title, $body, 'work_vacation_balance');
    }

    /**
     * Manda el correo si están encendidos el interruptor general y el de este
     * aviso. Un fallo del servidor de correo se registra y no se propaga: la
     * bandeja ya ha dejado constancia.
     *
     * @param list<string> $to       Destinatarios.
     * @param string       $title    Asunto.
     * @param string       $body     Texto.
     * @param string       $template Plantilla sin extensión (.html.twig y .txt.twig).
     * @param string       $url      Enlace del botón.
     * @param string       $cta      Texto del botón.
     */
    private function email(array $to, string $title, string $body, string $template, string $url, string $cta): void
    {
        if ([] === $to || !$this->settings->getBool(AppSettings::EMAIL_ENABLED) || !$this->settings->getBool(AppSettings::EMAIL_VACATION_BALANCE)) {
            return;
        }

        try {
            $this->mailer->send((new TemplatedEmail())
                ->to(...$to)
                ->subject('CSA Vega · '.$title)
                ->htmlTemplate($template.'.html.twig')
                ->textTemplate($template.'.txt.twig')
                ->context(['title' => $title, 'body' => $body, 'url' => $url, 'cta' => $cta]));
        } catch (TransportExceptionInterface $e) {
            $this->logger->error('No se pudo mandar el correo del saldo de vacaciones.', ['exception' => $e]);
        }
    }
}
