<?php

namespace App\Tests\Controller;

use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;
use App\Entity\ConsumerGroupRound;
use App\Entity\ConsumerGroupRoundItem;
use App\Entity\ConsumerGroupUnit;
use App\Entity\Producer;
use App\Service\AppSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Pantalla de pedido de la socia con un artículo con variantes: la tarjeta de la
 * familia lleva el nombre y cada fila de cantidad se rotula solo con su etiqueta.
 */
class PanelConsumerGroupVariantsTest extends AbstractPartnerAuthenticatedTest
{
    private ?KernelBrowser $client = null;

    /** @var list<object> Lo creado por el test, para borrarlo al acabar. */
    private array $created = [];

    protected function tearDown(): void
    {
        if ($this->client !== null) {
            $em = $this->em();
            $em->clear();
            foreach (array_reverse($this->created) as $entity) {
                $managed = $em->find($entity::class, $entity->getId());
                if ($managed !== null) {
                    $em->remove($managed);
                }
            }
            $em->flush();
        }

        parent::tearDown();
    }

    public function testCadaVarianteSeRotulaSoloConSuEtiqueta(): void
    {
        $round = $this->rondaConFamiliaYUnProductoSuelto();

        $crawler = $this->client->request('GET', '/panel/consumer-group/'.$round->getId());

        self::assertResponseIsSuccessful();
        $card = $crawler->filter('.cg-variants');
        self::assertCount(1, $card);
        self::assertStringContainsString('Camiseta CSA', $card->filter('.cg-variants__head')->text());

        $labels = $card->filter('.cg-order-line__label')->each(static fn ($label): string => trim(preg_replace('/\s+/', ' ', $label->text())));
        self::assertCount(2, $labels);
        self::assertStringStartsWith('S ·', $labels[0], 'La variante no repite el nombre de la familia.');
        self::assertStringStartsWith('L ·', $labels[1]);
        self::assertStringNotContainsString('Camiseta CSA', implode(' ', $labels));
    }

    public function testLoQueNoTieneFamiliaSigueConSuNombreCompleto(): void
    {
        $round = $this->rondaConFamiliaYUnProductoSuelto();

        $crawler = $this->client->request('GET', '/panel/consumer-group/'.$round->getId());

        $loose = $crawler->filter('.cg-order-line__label')->reduce(
            static fn ($label): bool => str_contains($label->text(), 'Delantal suelto'),
        );
        self::assertCount(1, $loose);
    }

    /**
     * Una ronda abierta con una familia de dos variantes (S y L) y un producto suelto.
     */
    private function rondaConFamiliaYUnProductoSuelto(): ConsumerGroupRound
    {
        $this->client = $this->createPartnerAuthenticatedClient();
        $this->client->getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $em = $this->em();

        $unit = $em->getRepository(ConsumerGroupUnit::class)->findOneBy(['name' => 'unidad']);
        if ($unit === null) {
            $unit = (new ConsumerGroupUnit())->setName('unidad');
            $em->persist($unit);
        }

        $producer = (new Producer())->setName('Merch '.uniqid());
        $family = (new ConsumerGroupProductFamily())->setProducer($producer)->setName('Camiseta CSA');
        $small = (new ConsumerGroupProduct())->setUnit($unit);
        $large = (new ConsumerGroupProduct())->setUnit($unit);
        $family->addVariant($small, 'S');
        $family->addVariant($large, 'L');
        $loose = (new ConsumerGroupProduct())->setName('Delantal suelto')->setUnit($unit);
        $producer->addProduct($loose);

        $round = (new ConsumerGroupRound())->setStatus(ConsumerGroupRound::STATUS_OPEN);
        $round->setTitle('Ronda variantes')->addProducer($producer)
            ->setOrdersCloseAt(new \DateTime('+3 days'))->setDeliveryDate(new \DateTime('+7 days'));
        $items = array_map(
            static fn (ConsumerGroupProduct $product): ConsumerGroupRoundItem => new ConsumerGroupRoundItem($round, $product, '15.00'),
            [$small, $large, $loose],
        );
        foreach ($items as $item) {
            $round->addItem($item);
        }

        foreach ([$producer, $family, $small, $large, $loose, $round, ...$items] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        // Se borra en orden inverso: ítems y ronda antes que productos y productor.
        $this->created = [$producer, $family, $small, $large, $loose, $round, ...$items];

        return $round;
    }

    private function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get('doctrine.orm.entity_manager');
    }
}
