<?php

namespace App\Tests\Entity;

use App\Entity\Budget;
use PHPUnit\Framework\TestCase;

/**
 * El nombre corto de un presupuesto: sin el año, sólo cuando el año es un prefijo.
 */
class BudgetTest extends TestCase
{
    /**
     * @dataProvider names
     */
    public function testShortNameDropsTheLeadingYear(string $name, string $expected): void
    {
        $this->assertSame($expected, (new Budget())->setYear(2027)->setName($name)->getShortName());
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'con el año delante' => ['2027 · A · Se queda una', 'A · Se queda una'];
        yield 'sin año' => ['Aprobado en asamblea. Revisión 1', 'Aprobado en asamblea. Revisión 1'];
        yield 'otro año' => ['2026 · Copia', '2026 · Copia'];
        yield 'sólo el año' => ['2027', '2027'];
        yield 'el año y el separador' => ['2027 ·', '2027 ·'];
        yield 'sin nombre' => ['', ''];
    }
}
