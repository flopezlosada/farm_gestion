<?php

namespace App\Tests\Service\ConsumerGroup;

use App\Service\ConsumerGroup\VariantLabels;
use PHPUnit\Framework\TestCase;

class VariantLabelsTest extends TestCase
{
    public function testColorPorTallaDaElProductoCartesianoEnOrden(): void
    {
        $labels = VariantLabels::fromSpec("Color: roja, azul\nTalla: S, M, L");

        self::assertSame(['Roja / S', 'Roja / M', 'Roja / L', 'Azul / S', 'Azul / M', 'Azul / L'], $labels);
    }

    public function testUnSoloAtributoYSinNombreDeAtributo(): void
    {
        self::assertSame(['S', 'M'], VariantLabels::fromSpec('S, M'));
        self::assertSame(['Verde', 'Rojo'], VariantLabels::fromSpec('Color: verde, rojo'));
    }

    public function testIgnoraVaciosRepetidosYLineasEnBlancoYEspaciosRaros(): void
    {
        $labels = VariantLabels::fromSpec("\n Talla :  s ,, S , m \r\n\r\n");

        self::assertSame(['S', 'M'], $labels);
    }

    public function testSinOpcionesEsUnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        VariantLabels::fromSpec("  \n Color:  , ");
    }

    public function testDemasiadasVariantesEsUnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('máximo');
        VariantLabels::fromSpec("A: 1,2,3,4,5,6,7,8\nB: 1,2,3,4,5,6,7,8");
    }

    public function testUnaEtiquetaDemasiadoLargaEsUnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        VariantLabels::fromSpec(str_repeat('a', 121));
    }
}
