<?php

namespace App\Tests\Command;

use App\Command\SendVacationCarryoverNoticesCommand;
use PHPUnit\Framework\TestCase;

/**
 * Los escalones del aviso de vacaciones arrastradas: 2 de enero, 15 de febrero y
 * 15 de marzo, y nada fuera de temporada.
 */
class SendVacationCarryoverNoticesCommandTest extends TestCase
{
    /**
     * @dataProvider days
     */
    public function testEscalonAlcanzado(string $ymd, ?int $step): void
    {
        $this->assertSame($step, SendVacationCarryoverNoticesCommand::stepFor(new \DateTimeImmutable($ymd)));
    }

    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function days(): iterable
    {
        yield '1 de enero, aún sin escalón' => ['2027-01-01', null];
        yield '2 de enero, primero' => ['2027-01-02', 1];
        yield '14 de febrero sigue en el primero' => ['2027-02-14', 1];
        yield '15 de febrero, segundo' => ['2027-02-15', 2];
        yield '15 de marzo, último' => ['2027-03-15', 3];
        yield '31 de marzo, último día' => ['2027-03-31', 3];
        yield '1 de abril, fuera de temporada' => ['2027-04-01', null];
        yield 'diciembre, fuera de temporada' => ['2027-12-15', null];
    }
}
