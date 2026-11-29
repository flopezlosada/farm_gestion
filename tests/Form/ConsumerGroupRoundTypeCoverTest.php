<?php

namespace App\Tests\Form;

use App\Entity\ConsumerGroupRound;
use App\Entity\Image;
use App\Form\ConsumerGroupRoundType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormInterface;

/**
 * La portada del aviso se elige entre las fotos que se ofrecen y solo entre
 * ellas: un id de imagen cualquiera no puede acabar de portada de un pedido.
 *
 * Sólo se miran los campos de portada, no la validez del formulario entero: el
 * productor (EntityType) pide una fila de BBDD que aquí no aporta nada.
 */
class ConsumerGroupRoundTypeCoverTest extends KernelTestCase
{
    public function testSinFotosQueOfrecerNoHayCamposDePortada(): void
    {
        $form = $this->open(new ConsumerGroupRound(), null);

        self::assertFalse($form->has('coverImage'));
        self::assertFalse($form->has('coverFile'));
    }

    public function testSeEligeUnaFotoOfrecida(): void
    {
        $round = new ConsumerGroupRound();
        $ofrecida = $this->image(11);

        $form = $this->open($round, [$this->image(10), $ofrecida]);
        $form->submit(['title' => 'Aceite', 'coverImage' => '11']);

        self::assertCount(0, $form->get('coverImage')->getErrors(true));
        self::assertSame($ofrecida, $round->getCoverImage());
    }

    public function testUnaFotoQueNoSeOfreceNoSeAcepta(): void
    {
        $round = new ConsumerGroupRound();

        $form = $this->open($round, [$this->image(10)]);
        $form->submit(['title' => 'Aceite', 'coverImage' => '999']);

        self::assertGreaterThan(0, \count($form->get('coverImage')->getErrors(true)));
        self::assertNull($round->getCoverImage());
    }

    public function testDejarLaAutomaticaQuitaLaPortadaElegida(): void
    {
        $elegida = $this->image(10);
        $round = (new ConsumerGroupRound())->setCoverImage($elegida);

        $form = $this->open($round, [$elegida]);
        $form->submit(['title' => 'Aceite', 'coverImage' => '']);

        self::assertNull($round->getCoverImage());
    }

    /**
     * @param list<Image>|null $choices
     */
    private function open(ConsumerGroupRound $round, ?array $choices): FormInterface
    {
        self::bootKernel();

        return static::getContainer()->get('form.factory')->create(ConsumerGroupRoundType::class, $round, [
            'csrf_protection' => false,
            'cover_choices'   => $choices,
        ]);
    }

    private function image(int $id): Image
    {
        $image = (new Image())->setImage('foto-' . $id . '.jpg')->setTitle('Foto ' . $id);
        (new \ReflectionProperty(Image::class, 'id'))->setValue($image, $id);

        return $image;
    }
}
