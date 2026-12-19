<?php

namespace App\Service\Staff;

use App\Entity\Worker;
use App\Repository\AbsenceRepository;
use App\Repository\HolidayRepository;
use App\Repository\WorkerVacationAdjustmentRepository;

/**
 * Calcula el saldo de vacaciones de un trabajador, con el arrastre del año
 * anterior.
 *
 * El arrastre NO se guarda: se deduce de lo aprobado y de los apuntes de cada
 * año, así que corregir una ausencia o un apunte antiguo corrige el saldo de
 * todos los años siguientes sin tareas de recálculo. Lo que sobra de un año pasa
 * entero al siguiente, sin tope; ese sobrante caduca el 31 de marzo.
 */
class VacationBalanceCalculator
{
    /** Primer año que recibe arrastre: antes de que existiera el arrastre no se regalan días retroactivos. */
    public const FIRST_CARRY_YEAR = 2027;

    /** Mes y día (m-d) en que caducan los días arrastrados. */
    public const CARRY_DEADLINE = '03-31';

    /** @var array<int, array<string, mixed>> Festivos por año natural, para no pedirlos una vez por trabajador. */
    private array $holidaysByYear = [];

    public function __construct(
        private readonly AbsenceRepository $absences,
        private readonly HolidayRepository $holidays,
        private readonly WorkerVacationAdjustmentRepository $adjustments,
        private readonly WorkingDayCounter $workingDays,
    ) {
    }

    /**
     * Saldo de un trabajador en un año.
     *
     * @param Worker             $worker Trabajador.
     * @param int                $year   Año natural.
     * @param \DateTimeImmutable $today  Hoy (decide si el arrastre ya caducó).
     *
     * @return VacationBalance
     */
    public function forYear(Worker $worker, int $year, \DateTimeImmutable $today): VacationBalance
    {
        $carryIn = 0;
        for ($previous = self::FIRST_CARRY_YEAR - 1; $previous < $year; ++$previous) {
            // Lo que sobra al terminar el año ya descuenta el arrastre caducado.
            $carryIn = max(0, $this->figures($worker, $previous, $carryIn, true)->remaining());
        }

        return $this->figures($worker, $year, $year < self::FIRST_CARRY_YEAR ? 0 : $carryIn, $today > self::deadline($year));
    }

    /**
     * Último día en que se pueden gastar los días arrastrados a un año.
     *
     * @param int $year Año al que llegan.
     *
     * @return \DateTimeImmutable
     */
    public static function deadline(int $year): \DateTimeImmutable
    {
        return new \DateTimeImmutable(sprintf('%d-%s', $year, self::CARRY_DEADLINE));
    }

    /**
     * Cifras de un año dado su arrastre de entrada.
     *
     * @param Worker $worker       Trabajador.
     * @param int    $year         Año natural.
     * @param int    $carryIn      Días que llegan del año anterior.
     * @param bool   $carryExpired Si se da por caducado el arrastre.
     *
     * @return VacationBalance
     */
    private function figures(Worker $worker, int $year, int $carryIn, bool $carryExpired): VacationBalance
    {
        $yearStart = new \DateTimeImmutable(sprintf('%d-01-01', $year));
        $yearEnd = new \DateTimeImmutable(sprintf('%d-12-31', $year));
        $deadline = self::deadline($year);
        $holidayDates = $this->holidaysByYear[$year] ??= $this->holidays->findNamesBetween($yearStart, $yearEnd);

        $used = 0;
        $usedUntilDeadline = 0;
        foreach ($this->absences->findApprovedVacationsForWorkerInYear($worker, $year) as $vacation) {
            $used += $this->workingDays->count($vacation->getStartDate(), $vacation->getEndDate(), $holidayDates, $yearStart, $yearEnd);
            $usedUntilDeadline += $this->workingDays->count($vacation->getStartDate(), $vacation->getEndDate(), $holidayDates, $yearStart, $deadline);
        }

        return new VacationBalance(
            $year,
            $worker->getAnnualVacationDays(),
            $this->adjustments->sumForWorkerInYear($worker, $year),
            $carryIn,
            $used,
            $usedUntilDeadline,
            $carryExpired,
        );
    }
}
