<?php

namespace App\Service\ConsumerGroup;

use App\Entity\ConsumerGroupCategory;
use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;
use App\Entity\ConsumerGroupUnit;
use App\Entity\Image;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Variantes de productos, añadidas de una en una.
 *
 * Cualquier producto suelto puede tener variantes: al añadirle la primera se
 * convierte en un artículo ({@see ConsumerGroupProductFamily}) y el propio producto
 * pasa a ser su primera variante. Cada variante es un {@see ConsumerGroupProduct}
 * normal (con su categoría, unidad y medias unidades), de modo que el resto del
 * módulo no distingue una variante de un producto suelto.
 */
class ConsumerGroupFamilies
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ConsumerGroupProductPhotos $photos,
    ) {
    }

    /**
     * Valores con los que se rellena el formulario de la siguiente variante: los del
     * producto de referencia (la última variante, o el producto suelto), porque lo
     * normal es que las hermanas se vendan igual.
     *
     * @return array{unit: ?ConsumerGroupUnit, category: ?ConsumerGroupCategory, halfUnits: bool}
     */
    public function defaultsFrom(?ConsumerGroupProduct $model): array
    {
        return [
            'unit'      => $model?->getUnit(),
            'category'  => $model?->getCategory(),
            'halfUnits' => $model?->isHalfUnits() ?? false,
        ];
    }

    /**
     * Añade la primera variante a un producto suelto. El producto se convierte en
     * artículo: este toma su nombre, su descripción y sus fotos, y el producto queda
     * como variante con la etiqueta {@see $currentLabel}. Todo o nada.
     *
     * @throws \InvalidArgumentException si el producto ya es una variante, o si
     *                                   alguna etiqueta está vacía o se repite
     */
    public function addFirstVariant(
        ConsumerGroupProduct $product,
        string $currentLabel,
        string $label,
        ConsumerGroupUnit $unit,
        ?ConsumerGroupCategory $category,
        bool $halfUnits,
        ?File $photo,
    ): ConsumerGroupProduct {
        if (null !== $product->getFamily()) {
            throw new \InvalidArgumentException('Este producto ya es una variante: añade la nueva desde su artículo.');
        }
        $currentLabel = $this->cleanLabel($currentLabel);
        $this->assertNewLabel([$currentLabel], $this->cleanLabel($label));

        return $this->em->wrapInTransaction(function () use ($product, $currentLabel, $label, $unit, $category, $halfUnits, $photo): ConsumerGroupProduct {
            $family = $this->promote($product, $currentLabel);

            return $this->addVariant($family, $label, $unit, $category, $halfUnits, $photo);
        });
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
        $label = $this->cleanLabel($label);
        $this->assertNewLabel(
            $family->getVariants()->map(static fn (ConsumerGroupProduct $v): string => (string) $v->getVariantLabel())->toArray(),
            $label,
        );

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
     * Crea el artículo a partir del producto suelto y deja el producto como su
     * primera variante. Las fotos se mueven (no se copian): el fichero es el mismo,
     * solo cambia a quién cuelga la {@see Image}.
     */
    private function promote(ConsumerGroupProduct $product, string $label): ConsumerGroupProductFamily
    {
        $family = (new ConsumerGroupProductFamily())
            ->setProducer($product->getProducer())
            ->setName(mb_substr($product->getName(), 0, 150))
            ->setDescription($product->getDescription());
        $this->em->persist($family);
        $this->em->flush();

        $images = $this->em->getRepository(Image::class)->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $product->getId());
        foreach ($images as $image) {
            $image->setObjectClass(ConsumerGroupProductFamily::OBJECT_CLASS);
            $image->setForeignKey((string) $family->getId());
        }
        $product->setDescription(null);
        $family->addVariant($product, $label);
        $this->em->flush();

        return $family;
    }

    /**
     * @throws \InvalidArgumentException si la etiqueta queda vacía
     */
    private function cleanLabel(string $label): string
    {
        $label = trim($label);
        if ('' === $label) {
            throw new \InvalidArgumentException('Escribe qué distingue a la variante, por ejemplo «Verde / L».');
        }

        return $label;
    }

    /**
     * @param string[] $existing etiquetas que ya tiene el artículo
     *
     * @throws \InvalidArgumentException si {@see $label} ya está, sin distinguir mayúsculas
     */
    private function assertNewLabel(array $existing, string $label): void
    {
        $key = mb_strtolower($label);
        foreach ($existing as $current) {
            if (mb_strtolower($current) === $key) {
                throw new \InvalidArgumentException(sprintf('Ya existe la variante «%s».', $label));
            }
        }
    }
}
