<?php

namespace App\Service\Staff;

use App\Entity\Absence;
use App\Entity\Worker;
use App\Repository\AbsenceRepository;
use App\Repository\HolidayRepository;
use App\Repository\WorkerRepository;
use App\Service\AppSettings;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Todo lo que espera a quien lleva el personal, en dos listas: lo que pide una
 * decisión o una acción suya ({@see self::build()} `actions`) y lo que conviene
 * revisar sin urgencia (`review`). Cada fila lleva a la pantalla donde se resuelve.
 *
 * Lo comparten la portada de gestión y el panel de Personal.
 */
class LaboralSummary
{
    /** Meses cerrados hacia atrás que el panel vigila; el resto, en la pantalla de pendientes. */
    public const MONTHS_BACK = 3;

    /** Días de antelación con que se avisa de que caducan las vacaciones arrastradas. */
    private const CARRY_WARNING = '-2 months';

    /** Tareas automáticas de Personal cuyo apagado deja a alguien sin aviso. */
    private const STAFF_TASKS = [
        AppSettings::CRON_STAFF_GAPS_DIGEST,
        AppSettings::CRON_STAFF_OPEN_SHIFT_ALERT,
        AppSettings::CRON_STAFF_MONTH_CLOSE_REMINDER,
        AppSettings::CRON_STAFF_MONTHLY_SUMMARY,
        AppSettings::CRON_VACATION_CARRYOVER,
    ];

    /**
     * @param AbsenceRepository         $absences   Ausencias.
     * @param WorkMonthClosing          $closing    Aprobación mensual del registro.
     * @param GapReport                 $gaps       Huecos y salidas abiertas.
     * @param WorkerRepository          $workers    Trabajadores.
     * @param HolidayRepository         $holidays   Festivos.
     * @param VacationBalanceCalculator $balances   Saldo de vacaciones.
     * @param AppSettings               $settings   Interruptores de la app.
     * @param UrlGeneratorInterface     $urls       Enlaces a las pantallas de Personal.
     */
    public function __construct(
        private readonly AbsenceRepository $absences,
        private readonly WorkMonthClosing $closing,
        private readonly GapReport $gaps,
        private readonly WorkerRepository $workers,
        private readonly HolidayRepository $holidays,
        private readonly VacationBalanceCalculator $balances,
        private readonly AppSettings $settings,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @param \DateTimeImmutable $today Hoy (a medianoche, hora de Madrid).
     * @param bool               $admin Si quien mira gobierna el sistema: añade festivos y avisos apagados.
     * @return array{actions: list<PanelItem>, review: list<PanelItem>, pending_months: int}
     *         `pending_months` = meses cerrados sin aprobar, para enlazar a la pantalla que lista lo que falta.
     */
    public function build(\DateTimeImmutable $today, bool $admin): array
    {
        $months = $this->monthItems($today);

        $actions = [
            ...$this->requestItems(),
            ...$months['items'],
            ...$this->gapItems($today),
            ...$this->openShiftItems($today),
            ...$this->openLeaveItems(),
            ...$this->undecidedBasketItems(),
            ...($admin ? $this->holidayItems($today) : []),
        ];

        $review = [
            ...$this->selfRegisteredItems($today),
            ...$this->incompleteWorkerItems(),
            ...$this->expiringCarryItems($today),
            ...($admin ? $this->disabledTaskItems() : []),
        ];

        return ['actions' => $actions, 'review' => $review, 'pending_months' => $months['count']];
    }

    /**
     * Solicitudes de ausencia por decidir.
     *
     * @return list<PanelItem>
     */
    private function requestItems(): array
    {
        return array_map(function (Absence $a): PanelItem {
            $label = mb_strtolower(Absence::TYPE_LABELS[$a->getType()] ?? 'una ausencia');
            $days = $a->getCalendarDayCount();

            return new PanelItem(
                sprintf('%s pide %s', $a->getWorker()->getName(), $label),
                sprintf('%s · %d día%s', $this->range($a), $days, $days === 1 ? '' : 's'),
                $this->url('staff_show', ['id' => $a->getWorker()->getId()]),
                'Decidir',
                'ochre',
            );
        }, $this->absences->findPendingRequests());
    }

    /**
     * Un asunto por cada uno de los últimos meses cerrados con algún trabajador
     * sin aprobar. Lo que falta de cada mes (días sin explicar) se ve en la fila.
     *
     * @return array{items: list<PanelItem>, count: int} `count` = meses con algo sin aprobar.
     */
    private function monthItems(\DateTimeImmutable $today): array
    {
        $items = [];
        $month = WorkMonth::containing($today)->previous();

        for ($i = 0; $i < self::MONTHS_BACK; ++$i) {
            $pending = $this->closing->pendingFor($month, $today);
            if ($pending !== []) {
                $items[] = $this->monthItem($month, $pending);
            }
            $month = $month->previous();
        }

        return ['items' => $items, 'count' => count($items)];
    }

    /**
     * @param WorkMonth                                                                 $month   Mes.
     * @param list<array{worker: Worker, sheet: array, close: null, issues: int}> $pending Filas sin aprobar.
     */
    private function monthItem(WorkMonth $month, array $pending): PanelItem
    {
        $parts = array_map(static fn (array $row): string => $row['issues'] > 0
            ? sprintf('%s: %d día%s por explicar', $row['worker']->getName(), $row['issues'], $row['issues'] === 1 ? '' : 's')
            : sprintf('%s: listo para aprobar', $row['worker']->getName()), $pending);
        $blocked = array_filter($pending, static fn (array $row): bool => $row['issues'] > 0) !== [];

        return new PanelItem(
            sprintf('Registro de %s sin aprobar', $month->label()),
            implode(' · ', $parts),
            $this->url('staff_month_close', ['year' => $month->year, 'month' => $month->month]),
            (string) count($pending),
            $blocked ? 'terra' : 'ochre',
        );
    }

    /**
     * Días sin fichar ni ausencia del mes en curso, por trabajador. Los de meses
     * cerrados ya salen en {@see self::monthItems()}: contarlos dos veces sólo
     * metería ruido.
     *
     * @return list<PanelItem>
     */
    private function gapItems(\DateTimeImmutable $today): array
    {
        $rows = $this->gaps->activeWorkersGaps(WorkMonth::containing($today)->start(), $today);

        return array_map(function (array $row): PanelItem {
            $n = count($row['gaps']);

            return new PanelItem(
                sprintf('%s: %d día%s sin fichar ni ausencia este mes', $row['worker']->getName(), $n, $n === 1 ? '' : 's'),
                implode(', ', array_map(static fn (\DateTimeImmutable $d): string => $d->format('d/m'), $row['gaps'])),
                $this->url('staff_gaps'),
                (string) $n,
                'ochre',
            );
        }, array_values($rows));
    }

    /**
     * Entradas sin salida de un día anterior.
     *
     * @return list<PanelItem>
     */
    private function openShiftItems(\DateTimeImmutable $today): array
    {
        return array_map(fn (array $row): PanelItem => new PanelItem(
            sprintf('%s no fichó la salida', $row['worker']->getName()),
            sprintf('Entró el %s a las %s', $row['since']->format('d/m'), $row['since']->format('H:i')),
            $this->url('staff_day', ['id' => $row['worker']->getId(), 'date' => $row['since']->format('Y-m-d')]),
            'Corregir',
            'terra',
        ), array_values($this->gaps->staleOpenShifts($today)));
    }

    /**
     * Bajas médicas sin fecha de alta.
     *
     * @return list<PanelItem>
     */
    private function openLeaveItems(): array
    {
        return array_map(fn (Absence $a): PanelItem => new PanelItem(
            sprintf('%s sigue de baja', $a->getWorker()->getName()),
            sprintf('Desde el %s, sin fecha de alta', $a->getStartDate()->format('d/m/Y')),
            $this->url('staff_show', ['id' => $a->getWorker()->getId()]),
            'Baja',
            'sky',
        ), $this->absences->findOpenSickLeaves());
    }

    /**
     * Quien deja de trabajar y recibe cesta, con la cesta sin decidir: su cuota
     * no se cobra hasta entonces.
     *
     * @return list<PanelItem>
     */
    private function undecidedBasketItems(): array
    {
        return array_map(fn (Worker $w): PanelItem => new PanelItem(
            sprintf('%s: falta decidir su cesta', $w->getName()),
            sprintf('Deja de trabajar el %s; mientras no se decida, su cuota no se cobra', $w->getLeaveDate()->format('d/m/Y')),
            $this->url('staff_edit', ['id' => $w->getId()]),
            'Decidir',
            'terra',
        ), $this->workers->findWithUndecidedBasket());
    }

    /**
     * Años sin festivos: el en curso siempre y el siguiente desde noviembre, que
     * es cuando se publica su calendario.
     *
     * @return list<PanelItem>
     */
    private function holidayItems(\DateTimeImmutable $today): array
    {
        $year = (int) $today->format('Y');
        $years = (int) $today->format('n') >= 11 ? [$year, $year + 1] : [$year];

        $missing = array_filter($years, fn (int $y): bool => $this->holidays->findNamesBetween(
            new \DateTimeImmutable(sprintf('%d-01-01', $y)),
            new \DateTimeImmutable(sprintf('%d-12-31', $y)),
        ) === []);

        return array_map(fn (int $y): PanelItem => new PanelItem(
            sprintf('Faltan los festivos de %d', $y),
            'Sin ellos, un festivo entre semana sale como día sin fichar',
            $this->url('staff_holidays'),
            'Importar',
            'ochre',
        ), array_values($missing));
    }

    /**
     * Bajas y permisos que ha registrado el propio trabajador esta semana: no
     * pasan por aprobación, así que si no salieran aquí sólo se verían en la ficha.
     *
     * @return list<PanelItem>
     */
    private function selfRegisteredItems(\DateTimeImmutable $today): array
    {
        return array_map(function (Absence $a): PanelItem {
            $detail = $a->isOpen() ? $a->getStartDate()->format('d/m/Y') . ', sin alta' : $this->range($a);

            return new PanelItem(
                sprintf('%s · %s', $a->getWorker()->getName(), Absence::TYPE_LABELS[$a->getType()] ?? 'Ausencia'),
                sprintf('%s · registrada el %s', $detail, $a->getCreated()?->format('d/m')),
                $this->url('staff_show', ['id' => $a->getWorker()->getId()]),
                'Nueva',
                'sky',
            );
        }, $this->absences->findSelfRegisteredSince($today->modify('-7 days')));
    }

    /**
     * Trabajadores activos sin tipo de jornada: sin él no se sabe si hay que
     * mandarles el resumen mensual.
     *
     * @return list<PanelItem>
     */
    private function incompleteWorkerItems(): array
    {
        $incomplete = array_filter($this->workers->findActive(), static fn (Worker $w): bool => $w->getWorkdayType() === null);

        return array_map(fn (Worker $w): PanelItem => new PanelItem(
            sprintf('Falta el tipo de jornada de %s', $w->getName()),
            'Si trabaja a tiempo parcial, la ley obliga a darle cada mes el resumen de sus horas',
            $this->url('staff_edit', ['id' => $w->getId()]),
            'Completar',
            'ochre',
        ), array_values($incomplete));
    }

    /**
     * Días del año pasado sin gastar que caducan el 31 de marzo, desde dos meses antes.
     *
     * @return list<PanelItem>
     */
    private function expiringCarryItems(\DateTimeImmutable $today): array
    {
        $year = (int) $today->format('Y');
        $deadline = VacationBalanceCalculator::deadline($year);
        if ($today > $deadline || $today < $deadline->modify(self::CARRY_WARNING)) {
            return [];
        }

        $items = [];
        foreach ($this->workers->findActive() as $worker) {
            $pending = $this->balances->forYear($worker, $year, $today)->carryPending();
            if ($pending > 0) {
                $items[] = new PanelItem(
                    sprintf('%s pierde %d día%s de vacaciones', $worker->getName(), $pending, $pending === 1 ? '' : 's'),
                    sprintf('Del año pasado, caducan el %s', $deadline->format('d/m/Y')),
                    $this->url('staff_show', ['id' => $worker->getId()]),
                    (string) $pending,
                    'ochre',
                );
            }
        }

        return $items;
    }

    /**
     * Un único asunto con los avisos automáticos de Personal que están apagados:
     * mientras lo estén, nadie recibe ese aviso.
     *
     * @return list<PanelItem>
     */
    private function disabledTaskItems(): array
    {
        $off = array_filter(self::STAFF_TASKS, fn (string $task): bool => !$this->settings->getBool($task));
        if ($off === []) {
            return [];
        }

        return [new PanelItem(
            sprintf('%d aviso%s automático%s de Personal apagado%s', count($off), count($off) === 1 ? '' : 's', count($off) === 1 ? '' : 's', count($off) === 1 ? '' : 's'),
            implode(' · ', array_map(static fn (string $task): string => AppSettings::BOOLEANS[$task]['label'], $off)),
            $this->url('settings_index'),
            'Revisar',
            'sky',
        )];
    }

    /**
     * @param Absence $a Ausencia con fin.
     */
    private function range(Absence $a): string
    {
        $from = $a->getStartDate()->format('d/m/Y');

        return $a->getEndDate() == $a->getStartDate() ? $from : $from . ' – ' . $a->getEndDate()->format('d/m/Y');
    }

    /**
     * @param string               $route  Nombre de la ruta.
     * @param array<string, mixed> $params Parámetros.
     */
    private function url(string $route, array $params = []): string
    {
        return $this->urls->generate($route, $params);
    }
}
