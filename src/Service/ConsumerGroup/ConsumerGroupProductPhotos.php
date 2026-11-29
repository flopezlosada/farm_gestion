<?php

namespace App\Service\ConsumerGroup;

use App\Entity\ConsumerGroupCategory;
use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupUnit;
use App\Entity\Image;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Altas de producto con sus fotos y duplicado de productos.
 *
 * Las fotos son {@see Image} polimórficas (clase lógica + id del producto), así
 * que necesitan el id del producto: el alta persiste primero el producto y luego
 * cuelga las fotos, todo en una transacción.
 */
class ConsumerGroupProductPhotos
{
    /** Sufijo del nombre de un producto duplicado. */
    private const COPY_SUFFIX = ' (copia)';

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Guarda un producto nuevo junto con sus fotos.
     *
     * @param File[]   $files   ficheros de imagen ya validados (puede estar vacío)
     * @param callable $afterId se invoca dentro de la transacción, con el producto ya con id
     *                          (para dejar rastro en el registro de eventos)
     */
    public function persistWithPhotos(ConsumerGroupProduct $product, array $files, ?callable $afterId = null): void
    {
        $this->em->wrapInTransaction(function () use ($product, $files, $afterId): void {
            $this->em->persist($product);
            $this->em->flush();
            $this->attach($product, $files);
            if (null !== $afterId) {
                $afterId($product);
            }
            $this->em->flush();
        });
    }

    /**
     * Precarga categoría y unidad en un producto nuevo (para el alta en serie).
     * Ignora ids que no existan.
     */
    public function prefill(ConsumerGroupProduct $product, ?int $categoryId, ?int $unitId): void
    {
        if (null !== $categoryId) {
            $product->setCategory($this->em->find(ConsumerGroupCategory::class, $categoryId));
        }
        if (null !== $unitId) {
            $product->setUnit($this->em->find(ConsumerGroupUnit::class, $unitId));
        }
    }

    /**
     * Cuelga ficheros de imagen como fotos del producto, con el nombre del producto
     * como título. Persiste las imágenes; no hace flush.
     *
     * @param File[] $files
     */
    public function attach(ConsumerGroupProduct $product, array $files): void
    {
        foreach ($files as $file) {
            $this->addPhoto($product, $file, $product->getName());
        }
    }

    /**
     * Persiste una foto del producto a partir de un fichero.
     */
    private function addPhoto(ConsumerGroupProduct $product, File $file, string $title): void
    {
        $this->addPhotoTo(ConsumerGroupProduct::OBJECT_CLASS, (int) $product->getId(), $file, $title);
    }

    /**
     * Persiste una foto colgada de cualquier entidad con media polimórfica (producto
     * o familia).
     */
    public function addPhotoTo(string $objectClass, int $foreignKey, File $file, string $title): void
    {
        $image = new Image();
        $image->setFile($file);
        $image->setTitle($title);
        $image->setObjectClass($objectClass);
        $image->setForeignKey((string) $foreignKey);
        $image->setSingle(false);
        $this->em->persist($image);
    }

    /**
     * Copia un producto del catálogo con sus fotos y lo deja guardado.
     *
     * Cada foto se copia a un fichero propio: {@see Image::removeUpload()} borra el
     * fichero físico, así que compartirlo haría que borrar una foto estropease la otra.
     */
    public function duplicate(ConsumerGroupProduct $source): ConsumerGroupProduct
    {
        $copy = (new ConsumerGroupProduct())
            ->setProducer($source->getProducer())
            ->setCategory($source->getCategory())
            ->setUnit($source->getUnit())
            ->setHalfUnits($source->isHalfUnits())
            ->setDescription($source->getDescription())
            ->setName(mb_substr($source->getName(), 0, 180 - mb_strlen(self::COPY_SUFFIX)).self::COPY_SUFFIX)
            ->setSortOrder($source->getProducer()->getProducts()->count());

        $copies = [];
        foreach ($this->em->getRepository(Image::class)->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $source->getId()) as $photo) {
            $path = $photo->getAbsolutePath();
            if (null === $path || !is_file($path)) {
                continue;
            }
            $tmp = tempnam(sys_get_temp_dir(), 'cgdup');
            if (false === $tmp || !copy($path, $tmp)) {
                continue;
            }
            $copies[] = [new File($tmp), $photo->getTitle()];
        }

        $this->em->wrapInTransaction(function () use ($copy, $copies): void {
            $this->em->persist($copy);
            $this->em->flush();
            foreach ($copies as [$file, $title]) {
                $this->addPhoto($copy, $file, $title ?: $copy->getName());
            }
            $this->em->flush();
        });

        return $copy;
    }
}
