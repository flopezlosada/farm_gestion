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
 * Alta de familias de productos con sus variantes.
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
     * Crea la familia con una variante por etiqueta y le cuelga las fotos.
     *
     * @param list<string> $labels etiquetas de las variantes ({@see VariantLabels})
     * @param File[]       $files  fotos de la familia ya validadas
     */
    public function create(
        Producer $producer,
        string $name,
        ?string $description,
        ?ConsumerGroupCategory $category,
        ConsumerGroupUnit $unit,
        bool $halfUnits,
        array $labels,
        array $files,
    ): ConsumerGroupProductFamily {
        $family = (new ConsumerGroupProductFamily())
            ->setProducer($producer)
            ->setName($name)
            ->setDescription($description);

        $this->em->wrapInTransaction(function () use ($family, $producer, $category, $unit, $halfUnits, $labels, $files): void {
            $this->em->persist($family);
            $position = $producer->getProducts()->count();
            foreach ($labels as $label) {
                $variant = (new ConsumerGroupProduct())
                    ->setCategory($category)
                    ->setUnit($unit)
                    ->setHalfUnits($halfUnits)
                    ->setSortOrder($position++);
                $family->addVariant($variant, $label);
                $this->em->persist($variant);
            }
            $this->em->flush();
            $this->attachPhotos($family, $files);
            $this->em->flush();
        });

        return $family;
    }

    /**
     * Añade una variante a una familia existente, con la categoría, unidad y medias
     * unidades de las que ya tiene.
     *
     * @throws \InvalidArgumentException si la etiqueta está vacía o ya existe
     */
    public function addVariant(ConsumerGroupProductFamily $family, string $label): ConsumerGroupProduct
    {
        $label = trim($label);
        if ('' === $label) {
            throw new \InvalidArgumentException('Escribe qué distingue a la variante, por ejemplo «Verde / L».');
        }
        $template = $family->getVariants()->first() ?: null;
        if (null === $template) {
            throw new \InvalidArgumentException('La familia no tiene ninguna variante de la que copiar la unidad.');
        }
        foreach ($family->getVariants() as $existing) {
            if (0 === strcasecmp((string) $existing->getVariantLabel(), $label)) {
                throw new \InvalidArgumentException(sprintf('Ya existe la variante «%s».', $label));
            }
        }

        $variant = (new ConsumerGroupProduct())
            ->setCategory($template->getCategory())
            ->setUnit($template->getUnit())
            ->setHalfUnits($template->isHalfUnits())
            ->setSortOrder($family->getProducer()->getProducts()->count());
        $family->addVariant($variant, $label);
        $this->em->persist($variant);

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
