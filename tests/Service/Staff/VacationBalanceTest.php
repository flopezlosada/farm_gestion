<?php

namespace App\Tests\Service\Staff;

use App\Service\Staff\VacationBalance;
use PHPUnit\Framework\TestCase;

/**
 * Las cuentas del saldo: el arrastre se gasta primero y caduca el 31 de marzo.
 */
class VacationBalanceTest extends TestCase
{
    /** Antes del 31 de marzo el arrastre entero cuenta como disponible. */
    public function testAntesDeLaFechaElArrastreEntraEntero(): void
    {
        $balance = new VacationBalance(2027, 22, 2, 5, 3, 3, false);

        $this->assertSame(29, $balance->total());
        $this->assertSame(26, $balance->remaining());
        $this->assertSame(2, $balance->carryPending());
        $this->assertSame(0, $balance->carryLost());
    }

    /** Pasada la fecha, lo arrastrado y no gastado se pierde y deja de contar. */
    public function testPasadaLaFechaSePierdeLoNoGastado(): void
    {
        $balance = new VacationBalance(2027, 22, 0, 5, 8, 3, true);

        $this->assertSame(25, $balance->total());
        $this->assertSame(17, $balance->remaining());
        $this->assertSame(0, $balance->carryPending());
        $this->assertSame(2, $balance->carryLost());
    }

    /** Gastar más que el arrastre antes de la fecha no crea arrastre negativo ni pérdida. */
    public function testGastarMasQueElArrastreNoPierdeNada(): void
    {
        $balance = new VacationBalance(2027, 22, 0, 5, 12, 12, true);

        $this->assertSame(5, $balance->carryUsed());
        $this->assertSame(0, $balance->carryLost());
        $this->assertSame(15, $balance->remaining());
    }

    /** Un apunte negativo resta del saldo. */
    public function testUnApunteNegativoResta(): void
    {
        $balance = new VacationBalance(2027, 22, -2, 0, 0, 0, false);

        $this->assertSame(20, $balance->remaining());
    }
}
