<?php

namespace App\Tests\Service\Staff;

use App\Entity\Absence;
use App\Entity\Worker;
use App\Repository\AbsenceRepository;
use App\Repository\HolidayRepository;
use App\Repository\WorkerVacationAdjustmentRepository;
use App\Service\Staff\VacationBalanceCalculator;
use App\Service\Staff\WorkingDayCounter;
use PHPUnit\Framework\TestCase;

/**
 * El arrastre de un año al siguiente: se deduce de lo aprobado y de los apuntes,
 * sin guardarse, y empieza en 2027.
 */
class VacationBalanceCalculatorTest extends TestCase
{
    /** Antes del primer año con arrastre, el saldo no recibe nada del anterior. */
    public function testElAnoAnteriorAlPrimeroNoArrastra(): void
    {
        $balance = $this->calculator([], [])->forYear($this->worker(22), 2026, $this->day('2026-12-19'));

        $this->assertSame(0, $balance->carryIn);
        $this->assertSame(22, $balance->remaining());
    }

    /** Lo no gastado en 2026 llega entero a 2027, extras incluidos. */
    public function testLoQueSobraDe2026PasaA2027(): void
    {
        // 5 días laborables aprobados en 2026 (lun 2-vie 6 de noviembre) y 2 días extra.
        $calc = $this->calculator([2026 => [$this->vacation('2026-11-02', '2026-11-06')]], [2026 => 2]);

        $balance = $calc->forYear($this->worker(22), 2027, $this->day('2027-01-10'));

        $this->assertSame(19, $balance->carryIn);
        $this->assertSame(19, $balance->carryPending());
        $this->assertSame(41, $balance->remaining());
    }

    /** Pasado el 31 de marzo, el arrastre sin gastar se pierde. */
    public function testCaducaElTreintaYUnoDeMarzo(): void
    {
        // En 2027 se gastan 5 días de enero: del arrastre de 22 quedan 17 sin gastar.
        $calc = $this->calculator([2027 => [$this->vacation('2027-01-04', '2027-01-08')]], []);

        $balance = $calc->forYear($this->worker(22), 2027, $this->day('2027-04-01'));

        $this->assertSame(22, $balance->carryIn);
        $this->assertSame(17, $balance->carryLost());
        $this->assertSame(27, $balance->total());
        $this->assertSame(22, $balance->remaining());
    }

    /** El arrastre de 2028 no incluye el que caducó en 2027. */
    public function testElArrastreCaducadoNoPasaAlAnoSiguiente(): void
    {
        $calc = $this->calculator([], []);

        $balance = $calc->forYear($this->worker(22), 2028, $this->day('2028-01-10'));

        // 2026 sin gastar: 22 → 2027 arrastra 22, no gasta nada, caduca; 2027 deja 22 de convenio → 2028 recibe 22.
        $this->assertSame(22, $balance->carryIn);
    }

    /** Una vacación que cruza el 31 de marzo sólo gasta arrastre con los días hasta esa fecha. */
    public function testUnaVacacionQueCruzaElTreintaYUnoDeMarzo(): void
    {
        // Lun 29 de marzo a vie 2 de abril de 2027: 5 días, 3 hasta el 31.
        $calc = $this->calculator([2027 => [$this->vacation('2027-03-29', '2027-04-02')]], []);

        $balance = $calc->forYear($this->worker(22), 2027, $this->day('2027-04-01'));

        $this->assertSame(5, $balance->used);
        $this->assertSame(3, $balance->usedUntilDeadline);
        $this->assertSame(19, $balance->carryLost());
        $this->assertSame(20, $balance->remaining());
    }

    /** El propio 31 de marzo todavía no ha caducado el arrastre. */
    public function testElTreintaYUnoDeMarzoAunNoCaduca(): void
    {
        $balance = $this->calculator([], [])->forYear($this->worker(22), 2027, $this->day('2027-03-31'));

        $this->assertSame(22, $balance->carryPending());
    }

    /** Pasarse de saldo en un año no arrastra deuda al siguiente. */
    public function testElSaldoNegativoNoSeArrastra(): void
    {
        // 30 días laborables aprobados en 2026 con convenio de 22.
        $calc = $this->calculator([2026 => [$this->vacation('2026-09-01', '2026-10-12')]], []);

        $balance = $calc->forYear($this->worker(22), 2027, $this->day('2027-01-10'));

        $this->assertSame(0, $balance->carryIn);
    }

    /**
     * @param array<int, list<Absence>> $vacationsByYear Vacaciones aprobadas por año.
     * @param array<int, int>           $extraByYear     Días apuntados por año.
     */
    private function calculator(array $vacationsByYear, array $extraByYear): VacationBalanceCalculator
    {
        $absences = $this->createMock(AbsenceRepository::class);
        $absences->method('findApprovedVacationsForWorkerInYear')
            ->willReturnCallback(static fn (Worker $w, int $year): array => $vacationsByYear[$year] ?? []);

        $holidays = $this->createMock(HolidayRepository::class);
        $holidays->method('findNamesBetween')->willReturn([]);

        $adjustments = $this->createMock(WorkerVacationAdjustmentRepository::class);
        $adjustments->method('sumForWorkerInYear')
            ->willReturnCallback(static fn (Worker $w, int $year): int => $extraByYear[$year] ?? 0);

        return new VacationBalanceCalculator($absences, $holidays, $adjustments, new WorkingDayCounter());
    }

    private function worker(int $annualDays): Worker
    {
        return (new Worker())->setAnnualVacationDays($annualDays);
    }

    private function vacation(string $from, string $to): Absence
    {
        return (new Absence())
            ->setType(Absence::TYPE_VACATION)
            ->setStatus(Absence::STATUS_APPROVED)
            ->setStartDate($this->day($from))
            ->setEndDate($this->day($to));
    }

    private function day(string $ymd): \DateTimeImmutable
    {
        return new \DateTimeImmutable($ymd, new \DateTimeZone('Europe/Madrid'));
    }
}
