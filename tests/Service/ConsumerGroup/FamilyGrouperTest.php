<?php

namespace App\Tests\Service\ConsumerGroup;

use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;
use App\Service\ConsumerGroup\FamilyGrouper;
use PHPUnit\Framework\TestCase;

class FamilyGrouperTest extends TestCase
{
    public function testUnaFamiliaSaleUnaVezEnLaPosicionDeSuPrimeraVariante(): void
    {
        $camiseta = (new ConsumerGroupProductFamily())->setName('Camiseta');
        $miel = new ConsumerGroupProduct();
        $roja = new ConsumerGroupProduct();
        $camiseta->addVariant($roja, 'Roja');
        $queso = new ConsumerGroupProduct();
        $azul = new ConsumerGroupProduct();
        $camiseta->addVariant($azul, 'Azul');

        $groups = FamilyGrouper::group([$miel, $roja, $queso, $azul], static fn (ConsumerGroupProduct $p): ConsumerGroupProduct => $p);

        self::assertCount(3, $groups);
        self::assertNull($groups[0]['family']);
        self::assertSame($camiseta, $groups[1]['family']);
        self::assertSame([$roja, $azul], $groups[1]['entries']);
        self::assertNull($groups[2]['family']);
        self::assertSame([$queso], $groups[2]['entries']);
    }

    public function testEntradaSinProductoNoRompe(): void
    {
        $groups = FamilyGrouper::group([null], static fn (?object $e): ?ConsumerGroupProduct => $e);

        self::assertCount(1, $groups);
        self::assertNull($groups[0]['family']);
    }

    public function testListaVaciaDaCero(): void
    {
        self::assertSame([], FamilyGrouper::group([], static fn ($e) => $e));
    }
}
