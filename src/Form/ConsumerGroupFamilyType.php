<?php

namespace App\Form;

use App\Service\ConsumerGroup\VariantLabels;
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
            ->add('options', TextareaType::class, [
                'label'       => 'Opciones',
                'help'        => 'Una línea por atributo, con sus valores separados por comas. Se crea una variante por cada combinación (máx. '.VariantLabels::MAX_VARIANTS.').',
                'attr'        => ['rows' => 3, 'placeholder' => "Color: roja, azul\nTalla: S, M, L"],
                'constraints' => [new Assert\NotBlank()],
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
