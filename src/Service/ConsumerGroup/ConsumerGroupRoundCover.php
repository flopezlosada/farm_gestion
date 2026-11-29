<?php

namespace App\Service\ConsumerGroup;

use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;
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
 * usa la primera foto de los productos (o de su familia de variantes), en el orden en que se listan: así un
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

        $products = $this->products($round);
        $productIds = array_keys($products);
        $photos = $this->images()->findOneForObjects(ConsumerGroupProduct::OBJECT_CLASS, $productIds);
        $familyPhotos = $this->images()->findAllForObjects(ConsumerGroupProductFamily::OBJECT_CLASS, $this->familyIds($products));
        foreach ($products as $id => $product) {
            // La foto del propio producto y, si no tiene, la de su familia de
            // variantes: un producto «camiseta, talla M» muestra la de la camiseta.
            $photo = $photos[$id] ?? ($familyPhotos[$product->getFamily()?->getId()][0] ?? null);
            if (null !== $photo) {
                return $photo;
            }
        }

        return null;
    }

    /**
     * Las fotos entre las que se puede elegir portada: las propias del pedido y
     * todas las de sus productos (y las de sus familias de variantes), más la portada ya elegida aunque ya no esté en
     * ninguno de los dos grupos (si no, guardar el formulario la borraría).
     *
     * @param ConsumerGroupRound $round el pedido (ya guardado)
     *
     * @return list<Image> sin repetidas, con las propias primero
     */
    public function candidates(ConsumerGroupRound $round): array
    {
        $products = $this->products($round);
        $byProduct = $this->images()->findAllForObjects(ConsumerGroupProduct::OBJECT_CLASS, array_keys($products));
        $byFamily = $this->images()->findAllForObjects(ConsumerGroupProductFamily::OBJECT_CLASS, $this->familyIds($products));
        $own = $this->images()->findAllForObjects(ConsumerGroupRound::OBJECT_CLASS, [(int) $round->getId()])[(int) $round->getId()] ?? [];

        $candidates = $own;
        foreach ($products as $id => $product) {
            foreach ($byProduct[$id] ?? [] as $image) {
                $candidates[] = $image;
            }
            foreach ($byFamily[$product->getFamily()?->getId()] ?? [] as $image) {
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
     * Productos del pedido por id, en el orden en que se listan.
     *
     * @return array<int, ConsumerGroupProduct>
     */
    private function products(ConsumerGroupRound $round): array
    {
        $products = [];
        foreach ($round->getItems() as $item) {
            $product = $item->getProduct();
            if (null !== $product?->getId()) {
                $products[$product->getId()] ??= $product;
            }
        }

        return $products;
    }

    /**
     * Ids de las familias de variantes de esos productos, sin repetir.
     *
     * @param array<int, ConsumerGroupProduct> $products
     *
     * @return list<int>
     */
    private function familyIds(array $products): array
    {
        $ids = [];
        foreach ($products as $product) {
            $id = $product->getFamily()?->getId();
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
