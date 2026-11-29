<?php

namespace App\Form;

use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Alta de una variante de una familia (una talla, un color, un formato…): lo que la
 * distingue, su unidad y su foto. Sin clase de datos: el controlador lo traduce a un
 * producto de la familia. La unidad y la categoría viajan con la variante porque
 * pueden cambiar de una a otra (un bote de 1 kg y otro de 5 kg).
 */
class ConsumerGroupVariantType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('label', TextType::class, [
                'label'       => 'Variante',
                'attr'        => ['maxlength' => 120, 'placeholder' => 'S, Rojo, 5 kg…'],
                'constraints' => [new Assert\NotBlank(message: 'Escribe qué distingue a la variante.'), new Assert\Length(max: 120)],
            ])
            ->add('unit', EntityType::class, ConsumerGroupProductType::unitOptions() + ['constraints' => [new Assert\NotNull(message: 'Elige la unidad de venta.')]])
            ->add('category', EntityType::class, ConsumerGroupProductType::categoryOptions())
            ->add('halfUnits', CheckboxType::class, [
                'label'    => 'Se puede pedir en medias unidades',
                'required' => false,
            ])
            ->add('photo', FileType::class, [
                'label'       => 'Foto de esta variante',
                'required'    => false,
                'attr'        => ['accept' => 'image/*'],
                'constraints' => [new Assert\Image(maxSize: '6M')],
            ]);
    }
}
