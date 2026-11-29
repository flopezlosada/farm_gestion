<?php

namespace App\Form;

use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Alta de una variante de una familia (una talla, un color, un formato…): lo que la
 * distingue, su unidad y su foto. Sin clase de datos: el controlador lo traduce a un
 * producto de la familia. La unidad y la categoría viajan con la variante porque
 * pueden cambiar de una a otra (un bote de 1 kg y otro de 5 kg).
 *
 * Con `ask_current_label` pide además la etiqueta del producto suelto al que se le
 * añade su primera variante, porque ese producto pasa a ser una variante más.
 */
class ConsumerGroupVariantType extends AbstractType
{
    /**
     * Campos de la variante; con `ask_current_label`, antes, la etiqueta del producto actual.
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['ask_current_label']) {
            $builder->add('currentLabel', TextType::class, [
                'label'       => 'Cómo se llama la que ya existe',
                'attr'        => ['maxlength' => 120, 'placeholder' => '1 kg, Roja, M…'],
                'constraints' => [new Assert\NotBlank(message: 'Escribe cómo se llama la variante que ya existe.'), new Assert\Length(max: 120)],
            ]);
        }

        $builder
            ->add('label', TextType::class, [
                'label'       => 'Variante nueva',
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

    /**
     * `ask_current_label`: true al añadir la primera variante a un producto suelto.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['ask_current_label' => false]);
        $resolver->setAllowedTypes('ask_current_label', 'bool');
    }
}
