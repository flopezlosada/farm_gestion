<?php

namespace App\Tests\Service\Accounting\Remittance;

use App\Service\Accounting\Remittance\MembershipFeeSemester;
use App\Service\AppSettings;
use PHPUnit\Framework\TestCase;

/**
 * Cuándo avisa la agenda de la cuota de socix: desde el mes configurado de cada semestre
 * y sólo dentro de él.
 */
class MembershipFeeSemesterTest extends TestCase
{
    private function semester(int $firstMonth, int $secondMonth): MembershipFeeSemester
    {
        $stub = $this->createStub(AppSettings::class);
        $stub->method('getInt')->willReturnMap([
            [AppSettings::MEMBERSHIP_FEE_FIRST_MONTH, $firstMonth],
            [AppSettings::MEMBERSHIP_FEE_SECOND_MONTH, $secondMonth],
        ]);

        return new MembershipFeeSemester($stub);
    }

    /** @return array{string, string}|null */
    private static function window(MembershipFeeSemester $semester, string $today): ?array
    {
        $due = $semester->dueOn(new \DateTimeImmutable($today));

        return $due === null ? null : [$due[0]->format('Y-m-d'), $due[1]->format('Y-m-d')];
    }

    public function testNoAvisaAntesDelMesConfiguradoYAvisaDesdeEl(): void
    {
        $semester = $this->semester(6, 12);

        $this->assertNull(self::window($semester, '2026-11-30'), 'Noviembre es del 2.º semestre, que avisa en diciembre.');
        $this->assertSame(['2026-07-01', '2026-12-01'], self::window($semester, '2026-12-01'));
        $this->assertSame(['2026-01-01', '2026-06-01'], self::window($semester, '2026-06-30'));
        $this->assertNull(self::window($semester, '2026-01-15'));
    }

    public function testElMesDeAvisoEsConfigurable(): void
    {
        $semester = $this->semester(5, 10);

        $this->assertSame(['2026-01-01', '2026-06-01'], self::window($semester, '2026-05-02'));
        $this->assertNull(self::window($semester, '2026-09-30'));
        $this->assertSame(['2026-07-01', '2026-12-01'], self::window($semester, '2026-11-20'), 'Sigue avisando después de su mes mientras dure el semestre.');
    }

    public function testElSemestreSeNombraParaLosTextos(): void
    {
        $this->assertSame('1.er semestre', MembershipFeeSemester::label(new \DateTimeImmutable('2026-06-30')));
        $this->assertSame('2.º semestre', MembershipFeeSemester::label(new \DateTimeImmutable('2026-07-01')));
    }
}
