<?php

namespace App\Tests\Entity;

use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;
use App\Entity\Producer;
use PHPUnit\Framework\TestCase;

class ConsumerGroupProductFamilyTest extends TestCase
{
    public function testLaVarianteSeLlamaFamiliaPuntoEtiquetaYHeredaElProductor(): void
    {
        $producer = new Producer();
        $family = (new ConsumerGroupProductFamily())->setProducer($producer)->setName('Camiseta CSA');
        $variant = new ConsumerGroupProduct();

        $family->addVariant($variant, 'Roja / M');

        self::assertSame('Camiseta CSA · Roja / M', $variant->getName());
        self::assertTrue($variant->isVariant());
        self::assertSame($producer, $variant->getProducer());
    }

    public function testRenombrarLaFamiliaRenombraTodasLasVariantes(): void
    {
        $family = (new ConsumerGroupProductFamily())->setProducer(new Producer())->setName('Camiseta');
        $roja = new ConsumerGroupProduct();
        $azul = new ConsumerGroupProduct();
        $family->addVariant($roja, 'Roja')->addVariant($azul, 'Azul');

        $family->setName('Camiseta CSA');

        self::assertSame('Camiseta CSA · Roja', $roja->getName());
        self::assertSame('Camiseta CSA · Azul', $azul->getName());
    }

    public function testCambiarLaEtiquetaActualizaElNombre(): void
    {
        $family = (new ConsumerGroupProductFamily())->setProducer(new Producer())->setName('Gorra');
        $variant = new ConsumerGroupProduct();
        $family->addVariant($variant, 'S');

        $variant->setVariantLabel('XL');

        self::assertSame('Gorra · XL', $variant->getName());
    }

    public function testUnProductoSueltoConservaSuNombre(): void
    {
        $product = (new ConsumerGroupProduct())->setName('Miel');
        $product->refreshName();

        self::assertSame('Miel', $product->getName());
        self::assertFalse($product->isVariant());
    }

    public function testNombreLargoNoDesbordaLaColumna(): void
    {
        $family = (new ConsumerGroupProductFamily())->setProducer(new Producer())->setName(str_repeat('a', 150));
        $variant = new ConsumerGroupProduct();
        $family->addVariant($variant, str_repeat('b', 120));

        self::assertLessThanOrEqual(180, mb_strlen($variant->getName()));
    }
}
