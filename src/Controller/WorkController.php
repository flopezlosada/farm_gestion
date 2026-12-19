<?php

namespace App\Controller;

use App\Entity\Absence;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Entity\Worker;
use App\Repository\AbsenceRepository;
use App\Repository\HolidayRepository;
use App\Repository\TimeEntryRepository;
use App\Repository\WorkerVacationAdjustmentRepository;
use App\Repository\WorkScheduleRepository;
use App\Service\Staff\MonthGridBuilder;
use App\Service\Staff\MonthlyTimesheetReport;
use App\Service\Staff\ClosedWorkMonthException;
use App\Service\Staff\AbsenceNotifier;
use App\Service\Staff\ClosedWorkMonths;
use App\Service\Staff\PunchSequenceException;
use App\Service\Staff\ScheduleAutofill;
use App\Service\Staff\TimeClock;
use App\Service\Staff\TimesheetPdfRenderer;
use App\Service\Staff\TimeEntryCorrector;
use App\Service\Staff\TimeInputParser;
use App\Service\Staff\VacationBalanceCalculator;
use App\Service\Staff\WorkdayBuilder;
use App\Service\Staff\WorkingDayCounter;
use App\Service\Staff\YearCalendarBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Panel propio del trabajador (faceta laboral): fichar, su calendario de jornada
 * con corrección en autoservicio, y sus vacaciones. Espejo del panel del socix
 * ({@see PanelController}) pero sobre el registro horario. Requiere ROLE_WORKER,
 * derivado de tener un Worker vinculado al User.
 *
 * El trabajador corrige sus PROPIOS fichajes sin aprobación (modelo Factorial:
 * la traza append-only es la garantía); las vacaciones sí las aprueba el
 * supervisor.
 *
 * Quien ya no trabaja aquí sólo CONSULTA: todo POST de este controller lo para
 * {@see \App\EventSubscriber\WorkerOnLeaveGuard}, también los que se añadan.
 */
#[Route('/work')]
#[IsGranted('FEATURE_LABORAL')]
#[IsGranted('ROLE_WORKER')]
class WorkController extends AbstractController
{
    /**
     * Fichar: estado actual (dentro/fuera), botón de fichar y fichajes de hoy.
     *
     * @param TimeClock           $clock
     * @param TimeEntryRepository $timeEntries
     * @return Response
     */
    #[Route('', name: 'work', methods: ['GET'])]
    public function index(TimeClock $clock, TimeEntryRepository $timeEntries): Response
    {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }

        $worker = $this->worker();
        [$from, $to] = $this->dayWindow(new \DateTimeImmutable('today', $this->madrid()));

        return $this->render('work/index.html.twig', [
            'worker' => $worker,
            'is_open' => $clock->hasOpenInterval($worker),
            'has_started' => $worker->hasStartedOn(Worker::today()),
            'today_entries' => $timeEntries->findEffectiveForWorkerBetween($worker, $from, $to),
        ]);
    }

    /**
     * Ficha el siguiente evento (entrada/salida según el estado).
     *
     * @param Request   $request
     * @param TimeClock $clock
     * @return Response
     */
    #[Route('/clock', name: 'work_clock', methods: ['POST'])]
    public function clock(Request $request, TimeClock $clock): Response
    {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }

        if (!$this->isCsrfTokenValid('work_clock', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return $this->redirectToRoute('work');
        }

        // Quien ya no trabaja aquí no llega: lo para WorkerOnLeaveGuard.
        try {
            $entry = $clock->clockNext($this->worker(), $this->getUser());
        } catch (PunchSequenceException $e) {
            $this->addFlash('error', $e->getMessage());
            return $this->redirectToRoute('work');
        }
        $this->addFlash('notice', $entry->getType() === TimeEntry::TYPE_IN
            ? 'Entrada fichada. ¡Buen trabajo!'
            : 'Salida fichada. ¡Hasta la próxima!');

        return $this->redirectToRoute('work');
    }

    /**
     * Mi calendario mensual de fichajes. Cada día enlaza a su detalle.
     *
     * @param Request             $request
     * @param TimeEntryRepository $timeEntries
     * @param AbsenceRepository   $absences
     * @param WorkdayBuilder      $workdays
     * @param MonthGridBuilder    $gridBuilder
     * @param HolidayRepository   $holidays
     * @param WorkScheduleRepository $schedules
     * @return Response
     */
    #[Route('/calendar', name: 'work_calendar', methods: ['GET'])]
    public function calendar(
        Request $request,
        TimeEntryRepository $timeEntries,
        AbsenceRepository $absences,
        WorkdayBuilder $workdays,
        MonthGridBuilder $gridBuilder,
        HolidayRepository $holidays,
        WorkScheduleRepository $schedules,
    ): Response {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }

        $worker = $this->worker();
        $madrid = $this->madrid();
        $today = new \DateTimeImmutable('today', $madrid);

        $year = (int) $request->query->get('year', $today->format('Y'));
        $month = (int) $request->query->get('month', $today->format('n'));
        if ($month < 1 || $month > 12) {
            $month = (int) $today->format('n');
        }

        $monthStart = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $madrid);
        $monthEnd = $monthStart->modify('first day of next month');

        $entries = $timeEntries->findEffectiveForWorkerBetween($worker, $monthStart, $monthEnd);
        $totals = [];
        foreach ($workdays->buildDays($entries, $madrid) as $day) {
            $totals[$day['date']->format('Y-m-d')] = $day;
        }

        $covered = $absences->coveredDaysForWorkerBetween($worker, $monthStart, $monthEnd);

        $holidayDates = $holidays->findNamesBetween($monthStart, $monthEnd->modify('-1 day'));

        return $this->render('work/calendar.html.twig', [
            'worker' => $worker,
            'weeks' => $gridBuilder->build($year, $month, $madrid, $totals, $covered, $today, $worker->getRecordFloor(), $holidayDates, $schedules->workingWeekFor($worker)),
            'month_label' => $monthStart,
            'prev' => $monthStart->modify('-1 month'),
            'next' => $monthStart->modify('+1 month'),
        ]);
    }

    /**
     * Descarga el PDF del resumen mensual de la PROPIA jornada: el trabajador
     * tiene derecho a ver su registro cuando quiera, esté o no aprobado el mes.
     *
     * @param Request                $request
     * @param MonthlyTimesheetReport $report
     * @param TimesheetPdfRenderer   $pdf
     * @return Response
     */
    #[Route('/timesheet.pdf', name: 'work_timesheet_pdf', methods: ['GET'])]
    public function timesheetPdf(
        Request $request,
        MonthlyTimesheetReport $report,
        TimesheetPdfRenderer $pdf,
    ): Response {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }

        $worker = $this->worker();
        $madrid = $this->madrid();
        $today = new \DateTimeImmutable('today', $madrid);
        $currentYear = (int) $today->format('Y');

        $year = (int) $request->query->get('year', (string) $currentYear);
        if ($year < $currentYear - 10 || $year > $currentYear + 1) {
            $year = $currentYear;
        }
        $month = (int) $request->query->get('month', $today->format('n'));
        if ($month < 1 || $month > 12) {
            $month = (int) $today->format('n');
        }

        $sheet = $report->forMonth($worker, $year, $month, $madrid, $today);

        return $pdf->download($worker, $year, $month, $sheet, new \DateTimeImmutable('now', $madrid));
    }

    /**
     * Detalle de un día propio: fichajes de la jornada con corregir/anular/añadir.
     *
     * @param string              $date
     * @param TimeEntryRepository $timeEntries
     * @param WorkdayBuilder      $workdays
     * @param ScheduleAutofill    $autofill
     * @param ClosedWorkMonths    $closedMonths
     * @return Response
     */
    #[Route('/day/{date}', name: 'work_day', methods: ['GET'], requirements: ['date' => '\d{4}-\d{2}-\d{2}'])]
    public function day(string $date, TimeEntryRepository $timeEntries, WorkdayBuilder $workdays, ScheduleAutofill $autofill, ClosedWorkMonths $closedMonths): Response
    {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }

        $madrid = $this->madrid();
        $dayStart = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $madrid);
        if ($dayStart === false) {
            throw $this->createNotFoundException('Fecha no válida.');
        }
        [$from, $to] = $this->dayWindow($dayStart);
        $days = $workdays->buildDays($timeEntries->findEffectiveForWorkerBetween($this->worker(), $from, $to), $madrid);

        return $this->render('work/day.html.twig', [
            'worker' => $this->worker(),
            'date' => $dayStart,
            'segments' => $days[0]['segments'] ?? [],
            'total' => $days[0]['totalMinutes'] ?? 0,
            'open' => $days[0]['open'] ?? false,
            'anomaly' => $days[0]['anomaly'] ?? false,
            'can_autofill' => $autofill->isAvailableFor($this->worker(), $dayStart),
            'closed' => $closedMonths->isClosed($this->worker(), $dayStart),
        ]);
    }

    /**
     * Rellena con el horario habitual los fichajes que falten este día (botón
     * "rellenar con mi horario" del panel).
     *
     * @param Request         $request
     * @param string          $date
     * @param ScheduleAutofill $autofill
     * @return Response
     */
    #[Route('/day/{date}/autofill', name: 'work_day_autofill', methods: ['POST'], requirements: ['date' => '\d{4}-\d{2}-\d{2}'])]
    public function autofillDay(Request $request, string $date, ScheduleAutofill $autofill): Response
    {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }

        if (!$this->isCsrfTokenValid('work_entry', (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');
            return $this->redirectToRoute('work_day', ['date' => $date]);
        }

        $dayStart = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->madrid());
        if ($dayStart === false) {
            throw $this->createNotFoundException('Fecha no válida.');
        }

        $created = $autofill->fill($this->worker(), $dayStart, $this->getUser(), TimeEntry::SOURCE_SELF);
        $this->addFlash($created !== [] ? 'success' : 'notice', $created !== []
            ? sprintf('Se han añadido %d fichaje(s) con tu horario habitual.', count($created))
            : 'No había nada que rellenar: revisa que la hora encaje con lo ya fichado.');

        return $this->redirectToRoute('work_day', ['date' => $date]);
    }

    /**
     * Mis vacaciones: saldo del año, lista de mis solicitudes y formulario para
     * pedir nuevas.
     *
     * @param AbsenceRepository   $absences
     * @param HolidayRepository   $holidays
     * @param YearCalendarBuilder $yearCalendar
     * @return Response
     */
    #[Route('/vacations', name: 'work_vacations', methods: ['GET'])]
    public function vacations(Request $request, AbsenceRepository $absences, HolidayRepository $holidays, YearCalendarBuilder $yearCalendar, WorkingDayCounter $workingDays, VacationBalanceCalculator $balances, WorkerVacationAdjustmentRepository $adjustments): Response
    {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }

        $worker = $this->worker();
        $madrid = $this->madrid();
        // Año navegable: se puede mirar años pasados y el siguiente (pedir en
        // diciembre las vacaciones de Navidad del año que viene).
        $today = new \DateTimeImmutable('today', $madrid);
        $currentYear = (int) $today->format('Y');
        $year = (int) $request->query->get('year', (string) $currentYear);
        if ($year < $currentYear - 10 || $year > $currentYear + 1) {
            $year = $currentYear;
        }

        $mine = $worker->getAbsences()->toArray();
        usort($mine, static fn (Absence $a, Absence $b) => $b->getStartDate() <=> $a->getStartDate());

        // Festivos de una sola consulta que cubra el año Y todas las ausencias
        // mostradas. Una baja abierta se cuenta y se pinta hasta hoy.
        $yearStart = new \DateTimeImmutable(sprintf('%d-01-01', $year), $madrid);
        $yearEnd = new \DateTimeImmutable(sprintf('%d-12-31', $year), $madrid);
        $minDate = $yearStart;
        $maxDate = $yearEnd;
        foreach ($mine as $absence) {
            $minDate = $absence->getStartDate() < $minDate ? $absence->getStartDate() : $minDate;
            $maxDate = $absence->getEndDateOr($today) > $maxDate ? $absence->getEndDateOr($today) : $maxDate;
        }
        $holidayDates = $holidays->findNamesBetween($minDate, $maxDate);

        // ¿Hay festivos cargados para el año que se mira? (típico: el año que viene
        // aún no los tiene; se avisa de que el cálculo no los descuenta todavía).
        $yearPrefix = sprintf('%d-', $year);
        $yearHasHolidays = false;
        foreach (array_keys($holidayDates) as $hDate) {
            if (str_starts_with($hDate, $yearPrefix)) {
                $yearHasHolidays = true;
                break;
            }
        }

        // Saldo: días LABORABLES (sin findes ni festivos) con extras y arrastre.
        $balance = $balances->forYear($worker, $year, $today);

        // Días laborables de cada ausencia, para la etiqueta de la lista.
        $absenceWorkingDays = [];
        foreach ($mine as $absence) {
            $absenceWorkingDays[$absence->getId()] = $workingDays->count($absence->getStartDate(), $absence->getEndDateOr($today), $holidayDates);
        }

        $absenceDays = [];
        foreach ($mine as $absence) {
            if (!in_array($absence->getStatus(), [Absence::STATUS_APPROVED, Absence::STATUS_REQUESTED], true)) {
                continue;
            }
            $cursor = $absence->getStartDate() > $yearStart ? $absence->getStartDate() : $yearStart;
            $absenceEnd = $absence->getEndDateOr($today);
            $end = $absenceEnd < $yearEnd ? $absenceEnd : $yearEnd;
            while ($cursor <= $end) {
                $key = $cursor->format('Y-m-d');
                // La aprobada manda sobre la pendiente si solapan. Se guarda tipo y
                // estado: el calendario colorea por tipo y matiza por estado.
                if (!isset($absenceDays[$key]) || $absence->getStatus() === Absence::STATUS_APPROVED) {
                    $absenceDays[$key] = ['type' => $absence->getType(), 'status' => $absence->getStatus()];
                }
                $cursor = $cursor->modify('+1 day');
            }
        }

        return $this->render('work/vacations.html.twig', [
            'worker' => $worker,
            'year' => $year,
            'balance' => $balance,
            'adjustments' => $adjustments->findForWorkerInYear($worker, $year),
            'carry_deadline' => VacationBalanceCalculator::deadline($year),
            'my_absences' => $mine,
            'working_days' => $absenceWorkingDays,
            'current_year' => $currentYear,
            'min_year' => $absences->earliestStartYear($worker) ?? $currentYear,
            'year_has_holidays' => $yearHasHolidays,
            'today_ymd' => $today->format('Y-m-d'),
            'year_calendar' => $yearCalendar->build($year, $madrid, $today, $holidayDates, $absenceDays),
        ]);
    }

    /**
     * Solicita vacaciones (estado SOLICITADA, pendiente de aprobación).
     *
     * @param Request                $request
     * @param EntityManagerInterface $em
     * @param AbsenceRepository      $absences
     * @param ClosedWorkMonths       $closedMonths
     * @param AbsenceNotifier        $notifier
     * @return Response
     */
    #[Route('/vacations/request', name: 'work_vacation_request', methods: ['POST'])]
    public function requestVacation(Request $request, EntityManagerInterface $em, AbsenceRepository $absences, ClosedWorkMonths $closedMonths, AbsenceNotifier $notifier): Response
    {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }

        if (!$this->isCsrfTokenValid('work_vacation', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return $this->redirectToRoute('work_vacations');
        }

        $start = $this->parseDate((string) $request->request->get('start_date'));
        $end = $this->parseDate((string) $request->request->get('end_date'));
        if ($start === null || $end === null || $end < $start) {
            $this->addFlash('error', 'Revisa las fechas: indica un desde y un hasta válidos.');
            return $this->redirectToRoute('work_vacations');
        }

        if ($absences->findOverlappingForWorker($this->worker(), $start, $end) !== []) {
            $this->addFlash('error', 'Ya tienes una ausencia en esas fechas. Cancélala antes de pedir otra.');
            return $this->redirectToRoute('work_vacations');
        }

        // Un mes ya aprobado no admite ausencias nuevas: la baja o el permiso
        // entrarían directos, y unas vacaciones no se podrían aprobar.
        try {
            $closedMonths->assertRangeOpen($this->worker(), $start, $end);
        } catch (ClosedWorkMonthException $e) {
            $this->addFlash('error', $e->getMessage());
            return $this->redirectToRoute('work_vacations');
        }

        // El trabajador puede pedir vacaciones, permiso o baja. Solo las vacaciones
        // descuentan saldo; baja y permiso quedan como ausencia justificada (la baja,
        // en rigor, se acredita con el parte médico: aquí solo se deja constancia).
        $type = (string) $request->request->get('type', Absence::TYPE_VACATION);
        if (!in_array($type, [Absence::TYPE_VACATION, Absence::TYPE_PERMIT, Absence::TYPE_SICK_LEAVE], true)) {
            $type = Absence::TYPE_VACATION;
        }

        // Ni la baja médica ni el permiso retribuido se aprueban: la baja la
        // determina el parte médico, y el permiso del art. 37.3 ET es un derecho
        // del trabajador (previo aviso y justificación), no una concesión
        // discrecional de la empresa, que solo puede objetar defectos de forma.
        // Ambos se registran directos. Solo las vacaciones, cuya fecha es de común
        // acuerdo (art. 38 ET), pasan por la aprobación del supervisor.
        $autoApproved = in_array($type, [Absence::TYPE_SICK_LEAVE, Absence::TYPE_PERMIT], true);
        $status = $autoApproved ? Absence::STATUS_APPROVED : Absence::STATUS_REQUESTED;

        $absence = (new Absence())
            ->setWorker($this->worker())
            ->setType($type)
            ->setStartDate($start)
            ->setEndDate($end)
            ->setStatus($status)
            ->setNote(trim((string) $request->request->get('note')) ?: null);

        $em->persist($absence);
        $em->flush();
        $notifier->requested($absence);
        $this->addFlash('notice', match (true) {
            $type === Absence::TYPE_SICK_LEAVE => 'Baja registrada.',
            $type === Absence::TYPE_PERMIT => 'Permiso registrado.',
            default => 'Solicitud enviada. Te avisaremos cuando se apruebe.',
        });

        return $this->redirectToRoute('work_vacations');
    }

    /**
     * Cancela una solicitud/vacación propia.
     *
     * @param Request                $request
     * @param Absence                $absence
     * @param EntityManagerInterface $em
     * @return Response
     */
    #[Route('/vacations/{absenceId}/cancel', name: 'work_vacation_cancel', methods: ['POST'], requirements: ['absenceId' => '\d+'])]
    public function cancelVacation(
        Request $request,
        #[MapEntity(id: 'absenceId')] Absence $absence,
        EntityManagerInterface $em,
    ): Response {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }

        if (!$this->isCsrfTokenValid('work_vacation', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('work_vacations');
        }

        if ($absence->getWorker()?->getId() !== $this->worker()->getId()) {
            throw $this->createNotFoundException('Esa ausencia no es tuya.');
        }

        $today = new \DateTimeImmutable('today', $this->madrid());

        switch ($absence->cancelAsOf($today)) {
            case Absence::CANCEL_TOO_LATE:
                $this->addFlash('error', 'Esa ausencia ya ha terminado; no se puede cancelar.');
                break;
            case Absence::CANCEL_FULL:
                $em->flush();
                $this->addFlash('notice', 'Solicitud cancelada.');
                break;
            case Absence::CANCEL_TRUNCATED:
                $em->flush();
                $this->addFlash('notice', sprintf(
                    'Cancelada a partir de mañana. Se conservan los días hasta hoy (%s).',
                    $today->format('d/m/Y'),
                ));
                break;
        }

        return $this->redirectToRoute('work_vacations');
    }

    /**
     * Añade un fichaje olvidado a una jornada propia.
     *
     * @param Request            $request
     * @param TimeEntryCorrector $corrector
     * @return Response
     */
    #[Route('/entry/add', name: 'work_entry_add', methods: ['POST'])]
    public function addEntry(Request $request, TimeEntryCorrector $corrector, TimeInputParser $timeInput): Response
    {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }

        if (!$this->isCsrfTokenValid('work_entry', (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');
            return $this->redirectToRoute('work');
        }

        $type = (string) $request->request->get('type');
        $occurredAt = $timeInput->composeDateTime((string) $request->request->get('date'), (string) $request->request->get('time'));
        if (!in_array($type, TimeEntry::TYPES, true) || $occurredAt === null) {
            $this->addFlash('error', 'Indica un tipo y una hora válidos.');
            return $this->redirectAfterEntry($request);
        }

        try {
            $corrector->addEntry($this->worker(), $type, $occurredAt, $this->getUser(), TimeEntry::SOURCE_SELF, $this->reasonOrDefault($request));
            $this->addFlash('success', 'Fichaje añadido.');
        } catch (PunchSequenceException|ClosedWorkMonthException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectAfterEntry($request);
    }

    /**
     * Corrige la hora de un fichaje propio.
     *
     * @param Request            $request
     * @param TimeEntry          $entry
     * @param TimeEntryCorrector $corrector
     * @return Response
     */
    #[Route('/entry/{entryId}/correct', name: 'work_entry_correct', methods: ['POST'], requirements: ['entryId' => '\d+'])]
    public function correctEntry(
        Request $request,
        #[MapEntity(id: 'entryId')] TimeEntry $entry,
        TimeEntryCorrector $corrector,
        TimeInputParser $timeInput,
    ): Response {
        if (($error = $this->guardOwnEntry($request, $entry)) !== null) {
            return $error;
        }

        $occurredAt = $timeInput->timeOnto($entry->getOccurredAt(), (string) $request->request->get('time'));
        if ($occurredAt === null) {
            $this->addFlash('error', 'Indica una hora válida.');
            return $this->redirectAfterEntry($request);
        }

        try {
            $corrector->correctTime($entry, $occurredAt, $this->getUser(), TimeEntry::SOURCE_SELF, $this->reasonOrDefault($request));
            $this->addFlash('success', 'Hora corregida.');
        } catch (PunchSequenceException|ClosedWorkMonthException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectAfterEntry($request);
    }

    /**
     * Anula un fichaje propio.
     *
     * @param Request            $request
     * @param TimeEntry          $entry
     * @param TimeEntryCorrector $corrector
     * @return Response
     */
    #[Route('/entry/{entryId}/void', name: 'work_entry_void', methods: ['POST'], requirements: ['entryId' => '\d+'])]
    public function voidEntry(
        Request $request,
        #[MapEntity(id: 'entryId')] TimeEntry $entry,
        TimeEntryCorrector $corrector,
    ): Response {
        if (($error = $this->guardOwnEntry($request, $entry)) !== null) {
            return $error;
        }

        try {
            $corrector->voidEntry($entry, $this->getUser(), $this->reasonOrDefault($request));
            $this->addFlash('success', 'Fichaje anulado.');
        } catch (ClosedWorkMonthException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectAfterEntry($request);
    }

    /**
     * Worker de la sesión.
     *
     * @return Worker
     */
    private function worker(): Worker
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->getWorker() instanceof Worker) {
            throw $this->createAccessDeniedException('Requiere ficha de trabajador.');
        }

        return $user->getWorker();
    }

    /**
     * @return \DateTimeZone Madrid.
     */
    private function madrid(): \DateTimeZone
    {
        return new \DateTimeZone('Europe/Madrid');
    }

    /**
     * Ventana [día, día+1) de un día de Madrid, para consultar fichajes. Todo se
     * almacena y compara en hora de Madrid (huso único), sin conversiones.
     *
     * @param \DateTimeImmutable $dayMadrid Medianoche del día en Madrid.
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private function dayWindow(\DateTimeImmutable $dayMadrid): array
    {
        return [$dayMadrid, $dayMadrid->modify('+1 day')];
    }

    /**
     * Valida CSRF y que el fichaje sea del trabajador de la sesión y siga vigente.
     *
     * @param Request   $request
     * @param TimeEntry $entry
     * @return RedirectResponse|null
     */
    private function guardOwnEntry(Request $request, TimeEntry $entry): ?RedirectResponse
    {
        if (($redirect = $this->ensureWorker()) !== null) {
            return $redirect;
        }
        if (!$this->isCsrfTokenValid('work_entry', (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');
            return $this->redirectAfterEntry($request);
        }
        if ($entry->getWorker()?->getId() !== $this->worker()->getId()) {
            throw $this->createNotFoundException('Ese fichaje no es tuyo.');
        }
        if ($entry->isVoided()) {
            $this->addFlash('warning', 'Ese fichaje ya estaba anulado.');
            return $this->redirectAfterEntry($request);
        }

        return null;
    }

    /**
     * Redirección tras tocar un fichaje: al día si venía de ahí (return_to), o a Fichar.
     *
     * @param Request $request
     * @return RedirectResponse
     */
    private function redirectAfterEntry(Request $request): RedirectResponse
    {
        $returnTo = (string) $request->request->get('return_to', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $returnTo) === 1) {
            return $this->redirectToRoute('work_day', ['date' => $returnTo]);
        }

        return $this->redirectToRoute('work');
    }

    /**
     * Convierte un input date (Y-m-d) en fecha, o null si no es válido.
     *
     * @param string $value
     * @return \DateTimeImmutable|null
     */
    private function parseDate(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date === false ? null : $date;
    }

    /**
     * Motivo desde el request con texto por defecto.
     *
     * @param Request $request
     * @return string
     */
    private function reasonOrDefault(Request $request): string
    {
        $reason = trim((string) $request->request->get('reason', ''));

        return $reason !== '' ? $reason : 'Corrección del trabajador';
    }

    /**
     * El User debe tener un Worker vinculado.
     *
     * @return RedirectResponse|null
     */
    private function ensureWorker(): ?RedirectResponse
    {
        $user = $this->getUser();
        if ($user instanceof User && $user->getWorker() instanceof Worker) {
            return null;
        }

        $this->addFlash('error', 'Tu usuaria no está vinculada a una ficha de trabajador.');

        return $this->redirectToRoute($this->isGranted('ROLE_ADMIN') ? 'dashboard' : 'homepage');
    }
}
