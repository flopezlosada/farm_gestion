<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Alta de una familia de variantes: lo común a todas (nombre, descripción, fotos).
 * Las variantes se añaden después, una a una ({@see ConsumerGroupVariantType}).
 * Sin clase de datos: el resultado lo traduce el controlador a la familia.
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
            ->add('description', TextareaType::class, [
                'label'    => 'Descripción',
                'required' => false,
                'attr'     => ['rows' => 3],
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
