<?php

namespace App\Service\ConsumerGroup;

use App\Entity\ConsumerGroupCategory;
use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;
use App\Entity\ConsumerGroupUnit;
use App\Entity\Producer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Alta de familias de productos y de sus variantes, de una en una.
 *
 * Cada variante es un {@see ConsumerGroupProduct} normal (con su categoría, unidad
 * y medias unidades), de modo que el resto del módulo no distingue una variante de
 * un producto suelto.
 */
class ConsumerGroupFamilies
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ConsumerGroupProductPhotos $photos,
    ) {
    }

    /**
     * Crea la familia, sin variantes, y le cuelga las fotos comunes.
     *
     * @param File[] $files fotos de la familia ya validadas
     */
    public function create(Producer $producer, string $name, ?string $description, array $files): ConsumerGroupProductFamily
    {
        $family = (new ConsumerGroupProductFamily())
            ->setProducer($producer)
            ->setName($name)
            ->setDescription($description);

        $this->em->wrapInTransaction(function () use ($family, $files): void {
            $this->em->persist($family);
            $this->em->flush();
            $this->attachPhotos($family, $files);
            $this->em->flush();
        });

        return $family;
    }

    /**
     * Valores con los que se rellena el formulario de la siguiente variante: los de la
     * última que se añadió, porque lo normal es que las hermanas se vendan igual.
     *
     * @return array{unit: ?ConsumerGroupUnit, category: ?ConsumerGroupCategory, halfUnits: bool}
     */
    public function defaultsFor(ConsumerGroupProductFamily $family): array
    {
        $last = $family->getVariants()->last() ?: null;

        return [
            'unit'      => $last?->getUnit(),
            'category'  => $last?->getCategory(),
            'halfUnits' => $last?->isHalfUnits() ?? false,
        ];
    }

    /**
     * Añade una variante a la familia, con su foto si la trae.
     *
     * La etiqueta repetida se detecta sin distinguir mayúsculas, también con tildes.
     *
     * @throws \InvalidArgumentException si la etiqueta está vacía o ya existe
     */
    public function addVariant(
        ConsumerGroupProductFamily $family,
        string $label,
        ConsumerGroupUnit $unit,
        ?ConsumerGroupCategory $category,
        bool $halfUnits,
        ?File $photo,
    ): ConsumerGroupProduct {
        $label = trim($label);
        if ('' === $label) {
            throw new \InvalidArgumentException('Escribe qué distingue a la variante, por ejemplo «Verde / L».');
        }
        $key = mb_strtolower($label);
        foreach ($family->getVariants() as $existing) {
            if (mb_strtolower((string) $existing->getVariantLabel()) === $key) {
                throw new \InvalidArgumentException(sprintf('Ya existe la variante «%s».', $label));
            }
        }

        $variant = (new ConsumerGroupProduct())
            ->setCategory($category)
            ->setUnit($unit)
            ->setHalfUnits($halfUnits)
            ->setSortOrder($family->getProducer()->getProducts()->count());
        $family->addVariant($variant, $label);

        $this->em->wrapInTransaction(function () use ($variant, $photo): void {
            $this->em->persist($variant);
            $this->em->flush();
            if (null !== $photo) {
                $this->photos->addPhotoTo(ConsumerGroupProduct::OBJECT_CLASS, (int) $variant->getId(), $photo, $variant->getName());
                $this->em->flush();
            }
        });

        return $variant;
    }

    /**
     * Cuelga fotos de la familia, con su nombre como título. Persiste; no hace flush.
     *
     * @param File[] $files
     */
    public function attachPhotos(ConsumerGroupProductFamily $family, array $files): void
    {
        foreach ($files as $file) {
            $this->photos->addPhotoTo(ConsumerGroupProductFamily::OBJECT_CLASS, (int) $family->getId(), $file, $family->getName());
        }
    }
}
