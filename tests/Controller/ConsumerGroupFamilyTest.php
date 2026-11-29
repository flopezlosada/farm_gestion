<?php

namespace App\Tests\Controller;

use App\Entity\ConsumerGroupOrder;
use App\Entity\ConsumerGroupOrderLine;
use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;
use App\Entity\ConsumerGroupRound;
use App\Entity\ConsumerGroupRoundItem;
use App\Entity\Partner;
use App\Entity\Producer;
use App\Service\AppSettings;

/**
 * Familias de variantes: el alta genera un producto por combinación y la variante
 * sigue siendo un producto normal en el pedido y en el CSV del productor.
 */
class ConsumerGroupFamilyTest extends AbstractAuthenticatedTest
{
    public function testAltaCreaLaFamiliaConSuPrimeraVariante(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $unit = $this->unidad();

        $url = '/gestion/consumer-group/producers/' . $producer->getId() . '/families/new';
        $crawler = $client->request('GET', $url);
        $form = $crawler->selectButton('Crear artículo')->form([
            'consumer_group_family[name]'         => 'Camiseta CSA',
            'consumer_group_family[unit]'         => (string) $unit->getId(),
            'consumer_group_family[firstVariant]' => 'S',
        ]);
        $client->submit($form);

        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $family = $em->getRepository(ConsumerGroupProductFamily::class)->findOneBy(['name' => 'Camiseta CSA']);
        self::assertNotNull($family);
        self::assertResponseRedirects('/gestion/consumer-group/families/' . $family->getId());
        self::assertCount(1, $family->getVariants());
        self::assertSame('Camiseta CSA · S', $family->getVariants()->first()->getName());
    }

    public function testSinPrimeraVarianteNoSeCreaNada(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $unit = $this->unidad();

        $crawler = $client->request('GET', '/gestion/consumer-group/producers/' . $producer->getId() . '/families/new');
        $form = $crawler->selectButton('Crear artículo')->form([
            'consumer_group_family[name]'         => 'Sin variante',
            'consumer_group_family[unit]'         => (string) $unit->getId(),
            'consumer_group_family[firstVariant]' => '',
        ]);
        $client->submit($form);

        self::assertResponseIsSuccessful();
        $em = self::getContainer()->get('doctrine')->getManager();
        self::assertNull($em->getRepository(ConsumerGroupProductFamily::class)->findOneBy(['name' => 'Sin variante']));
    }

    public function testLasVariantesSeAnadenUnaAUnaYHeredanLaUnidad(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $em = self::getContainer()->get('doctrine')->getManager();
        $producer = (new Producer())->setName('Merch ' . uniqid());
        $family = (new ConsumerGroupProductFamily())->setProducer($producer)->setName('Camiseta CSA');
        $first = (new ConsumerGroupProduct())->setUnit($this->unidad());
        $family->addVariant($first, 'S');
        foreach ([$producer, $family, $first] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $crawler = $client->request('GET', '/gestion/consumer-group/families/' . $family->getId());
        $form = $crawler->filter('form[action$="/variants"]')->form(['label' => 'M']);
        $client->submit($form);

        $em->clear();
        $family = $em->find(ConsumerGroupProductFamily::class, $family->getId());
        self::assertCount(2, $family->getVariants());
        $labels = $family->getVariants()->map(static fn (ConsumerGroupProduct $variant): ?string => $variant->getVariantLabel())->toArray();
        self::assertContains('M', $labels);
        self::assertSame($first->getUnit()->getId(), $family->getVariants()->last()->getUnit()->getId());
    }

    public function testElCsvDelProductorLeeFamiliaYVariante(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $em = self::getContainer()->get('doctrine')->getManager();

        $producer = (new Producer())->setName('Merch ' . uniqid());
        $family = (new ConsumerGroupProductFamily())->setProducer($producer)->setName('Camiseta CSA');
        $variant = (new ConsumerGroupProduct())->setUnit($this->unidad());
        $family->addVariant($variant, 'Roja / M');
        $round = (new ConsumerGroupRound())->setTitle('Merch')->setOrdersCloseAt(new \DateTime('+5 days'))
            ->setMinimumType(ConsumerGroupRound::MINIMUM_TYPE_NONE);
        $round->addProducer($producer);
        $item = new ConsumerGroupRoundItem($round, $variant, '12.00');
        $round->addItem($item);
        $partner = (new Partner())->setname('Ana')->setSurname('Merch ' . uniqid());
        $order = new ConsumerGroupOrder($round, $partner);
        $order->addLine(new ConsumerGroupOrderLine($order, $item, '2'));
        foreach ([$producer, $family, $variant, $round, $item, $partner, $order] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $client->request('GET', sprintf('/gestion/consumer-group/%d/export?producer=%d', $round->getId(), $producer->getId()));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Camiseta CSA · Roja / M', $client->getInternalResponse()->getContent());
    }

    private function unidad(): \App\Entity\ConsumerGroupUnit
    {
        $unit = $this->unidadGlobal('kg');
        self::getContainer()->get('doctrine')->getManager()->flush();

        return $unit;
    }

    private function productor(): Producer
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $producer = (new Producer())->setName('Merch ' . uniqid());
        $em->persist($producer);
        $em->flush();

        return $producer;
    }
}
