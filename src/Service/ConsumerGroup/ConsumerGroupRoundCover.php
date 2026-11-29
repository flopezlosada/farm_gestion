<?php

namespace App\Service\ConsumerGroup;

use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupRound;
use App\Entity\Image;
use App\Repository\ImageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * La foto de portada de un pedido del grupo de consumo.
 *
 * Es la que sale grande en el correo de «pedido abierto». Se elige entre las
 * fotos de los productos del pedido o se sube una propia
 * ({@see ConsumerGroupRound::OBJECT_CLASS}). Si no se ha elegido ninguna, se
 * usa la primera foto de los productos, en el orden en que se listan: así un
 * pedido con fotos siempre tiene portada sin que nadie tenga que decidirlo.
 */
class ConsumerGroupRoundCover
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * La portada efectiva del pedido: la elegida o, si no hay, la primera foto
     * de sus productos.
     *
     * @param ConsumerGroupRound $round el pedido
     *
     * @return Image|null null si el pedido no tiene ninguna foto
     */
    public function cover(ConsumerGroupRound $round): ?Image
    {
        if (null !== $round->getCoverImage()) {
            return $round->getCoverImage();
        }

        $productIds = $this->productIds($round);
        $photos = $this->images()->findOneForObjects(ConsumerGroupProduct::OBJECT_CLASS, $productIds);
        foreach ($productIds as $id) {
            if (isset($photos[$id])) {
                return $photos[$id];
            }
        }

        return null;
    }

    /**
     * Las fotos entre las que se puede elegir portada: las propias del pedido y
     * todas las de sus productos, más la portada ya elegida aunque ya no esté en
     * ninguno de los dos grupos (si no, guardar el formulario la borraría).
     *
     * @param ConsumerGroupRound $round el pedido (ya guardado)
     *
     * @return list<Image> sin repetidas, con las propias primero
     */
    public function candidates(ConsumerGroupRound $round): array
    {
        $productIds = $this->productIds($round);
        $byProduct = $this->images()->findAllForObjects(ConsumerGroupProduct::OBJECT_CLASS, $productIds);
        $own = $this->images()->findAllForObjects(ConsumerGroupRound::OBJECT_CLASS, [(int) $round->getId()])[(int) $round->getId()] ?? [];

        $candidates = $own;
        foreach ($productIds as $id) {
            foreach ($byProduct[$id] ?? [] as $image) {
                $candidates[] = $image;
            }
        }
        if (null !== $round->getCoverImage()) {
            $candidates[] = $round->getCoverImage();
        }

        $unique = [];
        foreach ($candidates as $image) {
            $unique[$image->getId()] ??= $image;
        }

        return array_values($unique);
    }

    /**
     * Guarda una foto subida como foto propia del pedido y la deja como
     * portada. El título es el del pedido: la foto no tiene otro nombre que dar.
     *
     * @param ConsumerGroupRound $round el pedido (ya guardado)
     * @param UploadedFile       $file  la foto subida
     */
    public function attachUpload(ConsumerGroupRound $round, UploadedFile $file): Image
    {
        $image = (new Image())
            ->setObjectClass(ConsumerGroupRound::OBJECT_CLASS)
            ->setForeignKey((string) $round->getId())
            ->setSingle(false)
            ->setTitle((string) $round->getTitle());
        $image->setFile($file);
        $this->entityManager->persist($image);
        $round->setCoverImage($image);

        return $image;
    }

    /**
     * Borra las fotos propias del pedido (y sus ficheros). Las de los productos
     * no se tocan: son del catálogo.
     *
     * @param ConsumerGroupRound $round el pedido que se borra
     */
    public function discardOwnPhotos(ConsumerGroupRound $round): void
    {
        foreach ($this->images()->findForObject(ConsumerGroupRound::OBJECT_CLASS, $round->getId()) as $image) {
            $this->entityManager->remove($image);
        }
    }

    /**
     * Ids de los productos del pedido, en el orden en que se listan.
     *
     * @return list<int>
     */
    private function productIds(ConsumerGroupRound $round): array
    {
        $ids = [];
        foreach ($round->getItems() as $item) {
            $id = $item->getProduct()?->getId();
            if (null !== $id) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    private function images(): ImageRepository
    {
        return $this->entityManager->getRepository(Image::class);
    }
}
