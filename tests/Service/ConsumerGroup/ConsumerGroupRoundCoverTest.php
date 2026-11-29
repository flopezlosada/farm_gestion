<?php

namespace App\Tests\Service\ConsumerGroup;

use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;
use App\Entity\ConsumerGroupRound;
use App\Entity\ConsumerGroupRoundItem;
use App\Entity\Image;
use App\Repository\ImageRepository;
use App\Service\ConsumerGroup\ConsumerGroupRoundCover;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Portada de un pedido: la elegida y, si no, la primera foto de sus productos.
 */
class ConsumerGroupRoundCoverTest extends TestCase
{
    /**
     * Con una portada elegida no hace falta mirar los productos: ni consulta.
     */
    public function testLaPortadaElegidaGanaSinConsultar(): void
    {
        $chosen = $this->image(50, 'elegida.jpg');
        $round = $this->round(5, [$this->product(7)])->setCoverImage($chosen);
        $repository = $this->createMock(ImageRepository::class);
        $repository->expects(self::never())->method('findOneForObjects');

        self::assertSame($chosen, $this->service($repository)->cover($round));
    }

    /**
     * Sin portada elegida se usa la primera foto de los productos, en el orden
     * en que se listan; los productos sin foto se saltan.
     */
    public function testSinElegirSeUsaLaPrimeraFotoDeLosProductos(): void
    {
        $first = $this->image(11, 'a.jpg');
        $second = $this->image(12, 'b.jpg');
        $repository = $this->createMock(ImageRepository::class);
        $repository->method('findOneForObjects')->willReturn([9 => $second, 8 => $first]);
        $repository->method('findAllForObjects')->willReturn([]);

        $cover = $this->service($repository)->cover($this->round(5, [$this->product(7), $this->product(8), $this->product(9)]));

        self::assertSame($first, $cover);
    }

    /**
     * Un pedido sin ninguna foto no tiene portada: el aviso sale sin ella.
     */
    public function testSinFotosNoHayPortada(): void
    {
        $repository = $this->createMock(ImageRepository::class);
        $repository->method('findOneForObjects')->willReturn([]);
        $repository->method('findAllForObjects')->willReturn([]);

        self::assertNull($this->service($repository)->cover($this->round(5, [$this->product(7)])));
    }

    /**
     * Un producto sin foto propia muestra la de su familia de variantes, y la
     * propia gana cuando existe.
     */
    public function testUnaVarianteSinFotoUsaLaDeSuFamilia(): void
    {
        $family = $this->family(3);
        $familyPhoto = $this->image(30, 'familia.jpg');
        $repository = $this->createMock(ImageRepository::class);
        $repository->method('findOneForObjects')->willReturn([]);
        $repository->method('findAllForObjects')->willReturnCallback(
            static fn (string $class): array => ConsumerGroupProductFamily::OBJECT_CLASS === $class ? [3 => [$familyPhoto]] : []
        );

        $cover = $this->service($repository)->cover($this->round(5, [$this->product(7)->setFamily($family)]));

        self::assertSame($familyPhoto, $cover);
    }

    /**
     * Para elegir se ofrecen las propias primero, luego todas las de cada
     * producto, y la ya elegida aunque ya no esté en ninguno de los dos grupos.
     * Sin repetir.
     */
    public function testLosCandidatosNoRepitenYIncluyenLaElegida(): void
    {
        $own = $this->image(1, 'propia.jpg');
        $a1 = $this->image(2, 'a1.jpg');
        $a2 = $this->image(3, 'a2.jpg');
        $orphan = $this->image(4, 'huerfana.jpg');
        $round = $this->round(5, [$this->product(7)])->setCoverImage($orphan);

        $repository = $this->createMock(ImageRepository::class);
        $repository->method('findAllForObjects')->willReturnCallback(
            static fn (string $class): array => match ($class) {
                ConsumerGroupProduct::OBJECT_CLASS => [7 => [$a1, $a2, $own]],
                ConsumerGroupRound::OBJECT_CLASS => [5 => [$own]],
                default => [],
            }
        );

        $candidates = $this->service($repository)->candidates($round);

        self::assertSame([$own, $a1, $a2, $orphan], $candidates);
    }

    /**
     * Una foto subida queda ligada al pedido, con su título, y como portada.
     */
    public function testUnaFotoSubidaQuedaComoPortadaPropia(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')->with(self::isInstanceOf(Image::class));
        $round = $this->round(5, [])->setTitle('Aceite de la cosecha');
        $path = tempnam(sys_get_temp_dir(), 'cover');

        try {
            $image = (new ConsumerGroupRoundCover($entityManager))->attachUpload($round, new UploadedFile($path, 'foto.jpg', 'image/jpeg', null, true));
        } finally {
            @unlink($path);
        }

        self::assertSame(ConsumerGroupRound::OBJECT_CLASS, $image->getObjectClass());
        self::assertSame('5', $image->getForeignKey());
        self::assertSame('Aceite de la cosecha', $image->getTitle());
        self::assertSame($image, $round->getCoverImage());
    }

    /**
     * Las fotos propias se borran con el pedido; las de los productos, no.
     */
    public function testAlBorrarElPedidoSeBorranSusFotosPropias(): void
    {
        $own = $this->image(1, 'propia.jpg');
        $repository = $this->createMock(ImageRepository::class);
        $repository->expects(self::once())->method('findForObject')->with(ConsumerGroupRound::OBJECT_CLASS, 5)->willReturn([$own]);
        $entityManager = $this->entityManager($repository);
        $entityManager->expects(self::once())->method('remove')->with($own);

        (new ConsumerGroupRoundCover($entityManager))->discardOwnPhotos($this->round(5, []));
    }

    private function service(ImageRepository $repository): ConsumerGroupRoundCover
    {
        return new ConsumerGroupRoundCover($this->entityManager($repository));
    }

    private function entityManager(ImageRepository $repository): EntityManagerInterface
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->with(Image::class)->willReturn($repository);

        return $entityManager;
    }

    /**
     * @param list<ConsumerGroupProduct> $products
     */
    private function round(int $id, array $products): ConsumerGroupRound
    {
        $round = new ConsumerGroupRound();
        (new \ReflectionProperty(ConsumerGroupRound::class, 'id'))->setValue($round, $id);
        foreach ($products as $product) {
            $round->addItem(new ConsumerGroupRoundItem($round, $product, '1.00'));
        }

        return $round;
    }

    private function product(int $id): ConsumerGroupProduct
    {
        $product = (new ConsumerGroupProduct())->setName('Producto ' . $id);
        (new \ReflectionProperty(ConsumerGroupProduct::class, 'id'))->setValue($product, $id);

        return $product;
    }

    private function family(int $id): ConsumerGroupProductFamily
    {
        $family = new ConsumerGroupProductFamily();
        (new \ReflectionProperty(ConsumerGroupProductFamily::class, 'id'))->setValue($family, $id);

        return $family;
    }

    private function image(int $id, string $file): Image
    {
        $image = (new Image())->setImage($file);
        (new \ReflectionProperty(Image::class, 'id'))->setValue($image, $id);

        return $image;
    }
}
