<?php

namespace App\Form;

use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Alta de una familia de variantes: lo común (nombre, descripción, categoría, unidad,
 * fotos) y las opciones de las que salen las variantes («Color: roja, azul»).
 * Sin clase de datos: el resultado lo traduce el controlador a la familia y sus variantes.
 */
class ConsumerGroupFamilyType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label'       => 'Artículo',
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 150)],
            ])
            ->add('category', EntityType::class, ConsumerGroupProductType::categoryOptions())
            ->add('unit', EntityType::class, ConsumerGroupProductType::unitOptions())
            ->add('halfUnits', CheckboxType::class, [
                'label'    => 'Se puede pedir en medias unidades',
                'required' => false,
            ])
            ->add('description', TextareaType::class, [
                'label'    => 'Descripción',
                'required' => false,
                'attr'     => ['rows' => 3],
            ])
            ->add('firstVariant', TextType::class, [
                'label'       => 'Primera variante',
                'help'        => 'Lo que la distingue: la talla, el color, el formato… Las demás se añaden desde la ficha del artículo, una a una.',
                'attr'        => ['placeholder' => 'S', 'maxlength' => 120],
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 120)],
            ])
            ->add('photos', FileType::class, [
                'label'       => 'Fotos',
                'mapped'      => false,
                'required'    => false,
                'multiple'    => true,
                'attr'        => ['accept' => 'image/*', 'data-csa-photo-picker' => '1'],
                'constraints' => [
                    new Assert\Count(max: ConsumerGroupProductType::MAX_PHOTOS_PER_SAVE),
                    new Assert\All([new Assert\Image(maxSize: '6M')]),
                ],
            ]);
    }
}
