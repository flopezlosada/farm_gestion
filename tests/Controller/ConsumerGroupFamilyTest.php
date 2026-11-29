<?php

namespace App\Tests\Controller;

use App\Entity\ConsumerGroupOrder;
use App\Entity\ConsumerGroupOrderLine;
use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;
use App\Entity\ConsumerGroupRound;
use App\Entity\ConsumerGroupRoundItem;
use App\Entity\ConsumerGroupUnit;
use App\Entity\Image;
use App\Entity\Partner;
use App\Entity\Producer;
use App\Service\AppSettings;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Familias de variantes: el artículo se crea sin variantes, estas se añaden de una
 * en una (cada una con su unidad y su foto) y siguen siendo productos normales en
 * el pedido y en el CSV del productor.
 */
class ConsumerGroupFamilyTest extends AbstractAuthenticatedTest
{
    public function testAltaCreaLaFamiliaSinVariantes(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();

        $crawler = $client->request('GET', '/gestion/consumer-group/producers/' . $producer->getId() . '/families/new');
        $form = $crawler->selectButton('Crear artículo')->form([
            'consumer_group_family[name]'        => 'Camiseta CSA',
            'consumer_group_family[description]' => '',
        ]);
        $client->submit($form);

        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $family = $em->getRepository(ConsumerGroupProductFamily::class)->findOneBy(['name' => 'Camiseta CSA', 'producer' => $producer->getId()]);
        self::assertNotNull($family);
        self::assertResponseRedirects('/gestion/consumer-group/families/' . $family->getId());
        self::assertCount(0, $family->getVariants());
        self::assertNull($family->getDescription());

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Todavía no tiene variantes');
        self::assertSelectorNotExists('table.prl-table');
    }

    public function testCadaVarianteLlevaSuUnidadYLaSiguienteSeRellenaConLaUltima(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $kg = $this->unidad('kg');
        $bote = $this->unidad('bote 5 kg');
        $familyId = $this->familia('Miso Midori', [])->getId();
        $showUrl = '/gestion/consumer-group/families/' . $familyId;

        $this->anadirVariante($client, $showUrl, ['label' => '1 kg', 'unit' => (string) $kg->getId(), 'halfUnits' => true]);
        self::assertResponseRedirects($showUrl);
        $this->anadirVariante($client, $showUrl, ['label' => '5 kg', 'unit' => (string) $bote->getId()]);
        self::assertResponseRedirects($showUrl);

        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $family = $em->find(ConsumerGroupProductFamily::class, $familyId);
        $byLabel = [];
        foreach ($family->getVariants() as $variant) {
            $byLabel[$variant->getVariantLabel()] = $variant;
        }
        self::assertSame(['1 kg', '5 kg'], array_keys($byLabel));
        self::assertSame($kg->getId(), $byLabel['1 kg']->getUnit()->getId());
        self::assertTrue($byLabel['1 kg']->isHalfUnits());
        self::assertSame($bote->getId(), $byLabel['5 kg']->getUnit()->getId());
        self::assertFalse($byLabel['5 kg']->isHalfUnits());
        self::assertSame('Miso Midori · 5 kg', $byLabel['5 kg']->getName());
        self::assertSame($family->getProducer()->getId(), $byLabel['5 kg']->getProducer()->getId());

        $crawler = $client->request('GET', $showUrl);
        self::assertSame((string) $bote->getId(), $crawler->filter('#consumer_group_variant_unit option[selected]')->attr('value'));
        self::assertSame('', (string) $crawler->filter('#consumer_group_variant_label')->attr('value'));
    }

    public function testLaEtiquetaRepetidaNoCreaOtraVarianteAunqueCambienMayusculasYTildes(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $unit = $this->unidad('kg');
        $familyId = $this->familia('Camiseta CSA', ['Única'])->getId();
        $showUrl = '/gestion/consumer-group/families/' . $familyId;

        $this->anadirVariante($client, $showUrl, ['label' => 'ÚNICA', 'unit' => (string) $unit->getId()]);

        self::assertResponseRedirects($showUrl);
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        self::assertCount(1, $em->find(ConsumerGroupProductFamily::class, $familyId)->getVariants());
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Ya existe la variante');
    }

    public function testLaVariantePuedeLlevarSuPropiaFoto(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $unit = $this->unidad('kg');
        $familyId = $this->familia('Camiseta CSA', [])->getId();
        $showUrl = '/gestion/consumer-group/families/' . $familyId;

        $this->anadirVariante($client, $showUrl, ['label' => 'Roja', 'unit' => (string) $unit->getId()], $this->sampleImage());

        self::assertResponseRedirects($showUrl);
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $variant = $em->find(ConsumerGroupProductFamily::class, $familyId)->getVariants()->first();
        self::assertInstanceOf(ConsumerGroupProduct::class, $variant);
        $photos = $em->getRepository(Image::class)->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $variant->getId());
        self::assertCount(1, $photos);
        self::assertSame('Camiseta CSA · Roja', $photos[0]->getTitle());
        self::assertSame([], $em->getRepository(Image::class)->findForObject(ConsumerGroupProductFamily::OBJECT_CLASS, $familyId));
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

    /**
     * Rellena y envía el formulario «Añadir variante» de la ficha de la familia.
     *
     * @param array<string, string|bool> $values campos de ConsumerGroupVariantType
     */
    private function anadirVariante(KernelBrowser $client, string $showUrl, array $values, ?string $photoPath = null): void
    {
        $crawler = $client->request('GET', $showUrl);
        $form = $crawler->filter('form[action$="/variants"]')->form();
        $form['consumer_group_variant[label]'] = (string) $values['label'];
        $form['consumer_group_variant[unit]']->select((string) $values['unit']);
        if ($values['halfUnits'] ?? false) {
            $form['consumer_group_variant[halfUnits]']->tick();
        } else {
            $form['consumer_group_variant[halfUnits]']->untick();
        }
        if (null !== $photoPath) {
            $form['consumer_group_variant[photo]']->upload($photoPath);
        }
        $client->submit($form);
    }

    /**
     * Familia guardada en la BBDD con las variantes indicadas (en kg). Deja el
     * EntityManager limpio para que la ficha lea las relaciones desde la BBDD.
     *
     * @param list<string> $labels
     */
    private function familia(string $name, array $labels): ConsumerGroupProductFamily
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $producer = (new Producer())->setName('Merch ' . uniqid());
        $family = (new ConsumerGroupProductFamily())->setProducer($producer)->setName($name);
        $em->persist($producer);
        $em->persist($family);
        foreach ($labels as $label) {
            $variant = (new ConsumerGroupProduct())->setUnit($this->unidad('kg'));
            $family->addVariant($variant, $label);
            $em->persist($variant);
        }
        $em->flush();
        $em->clear();

        return $family;
    }

    private function unidad(string $name = 'kg'): ConsumerGroupUnit
    {
        $unit = $this->unidadGlobal($name);
        self::getContainer()->get('doctrine')->getManager()->flush();

        return $unit;
    }

    private function sampleImage(): string
    {
        $path = sys_get_temp_dir() . '/cg-variant-photo-' . bin2hex(random_bytes(4)) . '.png';
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

        return $path;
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
