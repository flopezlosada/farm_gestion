<?php

namespace App\Form;

use App\Entity\ConsumerGroupCategory;
use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupUnit;
use App\Repository\ConsumerGroupCategoryRepository;
use App\Repository\ConsumerGroupUnitRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Una línea del catálogo de un {@see \App\Entity\Producer}: categoría, nombre,
 * unidad, descripción y si sigue activo. Entry_type de la colección dinámica
 * en {@see ProducerType}.
 *
 * SIN precio: el precio es de cada RONDA ({@see \App\Entity\ConsumerGroupRoundItem}),
 * no del catálogo — se pone al abrir/editar el pedido, nunca aquí.
 */
class ConsumerGroupProductType extends AbstractType
{
    /** Tope de fotos por guardado: acota el tamaño de la petición. */
    public const MAX_PHOTOS_PER_SAVE = 10;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add(...$this->nameField($builder->getData()))
            ->add('category', EntityType::class, self::categoryOptions())
            ->add('unit', EntityType::class, self::unitOptions())
            ->add('halfUnits', CheckboxType::class, [
                'label'    => 'Se puede pedir en medias unidades',
                'help'     => 'Márcalo en lo que se vende por peso (medio kilo de queso). Déjalo sin marcar en lo que viene en formato cerrado: una garrafa o una caja no se parten.',
                'required' => false,
            ])
            ->add('description', TextareaType::class, [
                'label'    => 'Descripción',
                'required' => false,
                'attr'     => ['rows' => 3],
            ]);

        if ($options['with_photos']) {
            // No mapeado: las fotos son Image polimórficas que cuelgan del producto
            // YA guardado (necesitan su id), así que las procesa el controlador.
            $builder->add('photos', FileType::class, [
                'label'       => 'Fotos',
                'mapped'      => false,
                'required'    => false,
                'multiple'    => true,
                'attr'        => ['accept' => 'image/*', 'data-csa-photo-picker' => '1'],
                'constraints' => [
                    new Assert\Count(max: self::MAX_PHOTOS_PER_SAVE),
                    new Assert\All([new Assert\Image(maxSize: '6M')]),
                ],
            ]);
        }

        if ($options['save_and_add']) {
            $builder->add('saveAndAdd', SubmitType::class, ['label' => 'Guardar y añadir otro']);
        }
    }

    /**
     * Campo que identifica al producto: su nombre, o —en una variante, cuyo nombre
     * sale de la familia— su etiqueta («Roja / M»).
     *
     * @return array{0: string, 1: class-string, 2: array<string, mixed>}
     */
    private function nameField(?ConsumerGroupProduct $product): array
    {
        return $product?->isVariant()
            ? ['variantLabel', TextType::class, ['label' => 'Variante', 'help' => 'Lo que la distingue dentro de «'.$product->getFamily().'», p. ej. «Roja / M».']]
            : ['name', TextType::class, ['label' => 'Producto']];
    }

    /**
     * Opciones del selector de categoría (compartidas con el alta de familias).
     *
     * @return array<string, mixed>
     */
    public static function categoryOptions(): array
    {
        return [
            'label'         => 'Categoría',
            'class'         => ConsumerGroupCategory::class,
            'choice_label'  => 'name',
            'required'      => false,
            'placeholder'   => 'Sin categoría',
            'query_builder' => static fn (ConsumerGroupCategoryRepository $r) => $r->createQueryBuilder('c')
                ->where('c.active = true')
                ->orderBy('c.sortOrder', 'ASC')->addOrderBy('c.name', 'ASC'),
        ];
    }

    /**
     * Opciones del selector de unidad de venta (compartidas con el alta de familias).
     *
     * @return array<string, mixed>
     */
    public static function unitOptions(): array
    {
        return [
            'label'         => 'Unidad de venta',
            'class'         => ConsumerGroupUnit::class,
            'choice_label'  => 'name',
            'placeholder'   => 'Elige una unidad…',
            'query_builder' => static fn (ConsumerGroupUnitRepository $r) => $r->createQueryBuilder('u')
                ->where('u.active = true')
                ->orderBy('u.sortOrder', 'ASC')->addOrderBy('u.name', 'ASC'),
        ];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'   => ConsumerGroupProduct::class,
            // Campo para subir fotos al guardar (alta y edición).
            'with_photos'  => false,
            // Botón que guarda y vuelve al alta conservando categoría y unidad.
            'save_and_add' => false,
        ]);
        $resolver->setAllowedTypes('with_photos', 'bool');
        $resolver->setAllowedTypes('save_and_add', 'bool');
    }
}
