<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use App\Entity\Image;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class ImageType extends AbstractType
{
    /**
     * @param FormBuilderInterface $builder
     * @param array $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options)
    {
        $builder
            ->add('file',null,array(
                "required"=>null===$builder->getData()->getId()?true:false,
                "label"=>"Imagen"
            ))
            // TextType explícito: la columna es TEXT (sin límite) y sin esto
            // Symfony adivina TextareaType. El título de una foto es una
            // línea corta en todos lados donde se usa (alt, title, leyenda
            // del lightbox) — el LAR ya lo pinta como <input> de siempre.
            ->add('title', TextType::class, array('label'=>'Título', 'required'=>$options['title_required']))
        ;
    }
    
    /**
     *  {@inheritdoc}
     */
    public function configureOptions(OptionsResolver $resolver)
    {
        $resolver->setDefaults(array(
            'data_class' => 'App\Entity\Image',
            // false: el título es opcional y quien procesa el formulario pone
            // uno por defecto (p.ej. el nombre del producto al que pertenece la foto).
            'title_required' => true,
            'validation_groups' => static fn (FormInterface $form): array => $form->getConfig()->getOption('title_required')
                ? ['Default', Image::GROUP_TITLED]
                : ['Default'],
        ));
        $resolver->setAllowedTypes('title_required', 'bool');
    }

    /**
     * @return string
     */
    public function getName()
    {
        return 'appbundle_image';
    }
}
