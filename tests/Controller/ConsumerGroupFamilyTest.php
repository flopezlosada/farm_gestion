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
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Variantes: cualquier producto suelto puede tenerlas. Al añadirle la primera se
 * convierte en artículo y él pasa a ser su primera variante; las demás se añaden
 * de una en una (cada una con su unidad y su foto) y siguen siendo productos
 * normales en el pedido y en el CSV del productor.
 */
class ConsumerGroupFamilyTest extends AbstractAuthenticatedTest
{
    public function testUnProductoSueltoSeConvierteEnArticuloAlAnadirleUnaVariante(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $kg = $this->unidad('kg');
        $bote = $this->unidad('bote 5 kg');
        $productId = $this->productoConFoto($client, 'Miso', 'Fermentado dos años', $kg);
        $productUrl = '/gestion/consumer-group/products/' . $productId;

        $crawler = $client->request('GET', $productUrl);
        self::assertSame((string) $kg->getId(), $crawler->filter('#consumer_group_variant_unit option[selected]')->attr('value'), 'La variante nueva parte de la unidad del producto.');
        $this->anadirVariante($client, $productUrl, ['currentLabel' => '1 kg', 'label' => '5 kg', 'unit' => (string) $bote->getId()], $this->sampleImage());

        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $product = $em->find(ConsumerGroupProduct::class, $productId);
        $family = $product->getFamily();
        self::assertNotNull($family);
        self::assertResponseRedirects('/gestion/consumer-group/families/' . $family->getId());
        self::assertSame('Miso', $family->getName());
        self::assertSame('Fermentado dos años', $family->getDescription());
        self::assertSame($product->getProducer()->getId(), $family->getProducer()->getId());

        self::assertSame('1 kg', $product->getVariantLabel());
        self::assertSame('Miso · 1 kg', $product->getName());
        self::assertNull($product->getDescription(), 'La descripción pasa al artículo.');
        self::assertSame($kg->getId(), $product->getUnit()->getId());

        $images = $em->getRepository(Image::class);
        self::assertSame([], $images->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $productId), 'Las fotos del producto pasan al artículo.');
        self::assertCount(1, $images->findForObject(ConsumerGroupProductFamily::OBJECT_CLASS, $family->getId()));

        $labels = $family->getVariants()->map(static fn (ConsumerGroupProduct $v): ?string => $v->getVariantLabel())->toArray();
        self::assertEqualsCanonicalizing(['1 kg', '5 kg'], $labels);
        $new = $family->getVariants()->filter(static fn (ConsumerGroupProduct $v): bool => '5 kg' === $v->getVariantLabel())->first();
        self::assertSame($bote->getId(), $new->getUnit()->getId());
        self::assertCount(1, $images->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $new->getId()), 'La variante nueva lleva su propia foto.');

        $crawler = $client->request('GET', $productUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[action$="/variants"]'), 'Una variante no gana variantes desde su ficha.');
        self::assertGreaterThan(0, $crawler->filter('a[href="/gestion/consumer-group/families/' . $family->getId() . '"]')->count(), 'Enlaza con su artículo.');

        $crawler = $client->request('GET', '/gestion/consumer-group/producers/' . $family->getProducer()->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('tr.cg-family-row img.cg-cat-row__photo'), 'La foto que tenía el producto se ve en la cabecera del artículo.');
    }

    public function testLaVarianteNuevaNoPuedeLlamarseComoLaQueYaExiste(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $kg = $this->unidad('kg');
        $productId = $this->productoConFoto($client, 'Camiseta', null, $kg);
        $productUrl = '/gestion/consumer-group/products/' . $productId;

        $this->anadirVariante($client, $productUrl, ['currentLabel' => 'Única', 'label' => 'ÚNICA', 'unit' => (string) $kg->getId()]);

        self::assertResponseRedirects($productUrl);
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $product = $em->find(ConsumerGroupProduct::class, $productId);
        self::assertNull($product->getFamily(), 'No se convierte a medias.');
        self::assertSame('Camiseta', $product->getName());
        self::assertSame([], $em->getRepository(ConsumerGroupProductFamily::class)->findBy(['producer' => $product->getProducer()->getId()]));
        self::assertCount(1, $em->getRepository(Image::class)->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $productId));
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Ya existe la variante');
    }

    public function testSinEtiquetaParaLaQueYaExisteNoSeConvierte(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $kg = $this->unidad('kg');
        $productId = $this->productoConFoto($client, 'Queso', null, $kg);
        $productUrl = '/gestion/consumer-group/products/' . $productId;

        $this->anadirVariante($client, $productUrl, ['currentLabel' => '  ', 'label' => 'Curado', 'unit' => (string) $kg->getId()]);

        self::assertResponseRedirects($productUrl);
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        self::assertNull($em->find(ConsumerGroupProduct::class, $productId)->getFamily());
    }

    public function testCadaVarianteLlevaSuUnidadYLaSiguienteSeRellenaConLaUltima(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $kg = $this->unidad('kg');
        $bote = $this->unidad('bote 5 kg');
        $familyId = $this->familia('Miso Midori', ['2 kg'])->getId();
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
        self::assertEqualsCanonicalizing(['2 kg', '1 kg', '5 kg'], array_keys($byLabel));
        self::assertSame($kg->getId(), $byLabel['1 kg']->getUnit()->getId());
        self::assertTrue($byLabel['1 kg']->isHalfUnits());
        self::assertSame($bote->getId(), $byLabel['5 kg']->getUnit()->getId());
        self::assertFalse($byLabel['5 kg']->isHalfUnits());
        self::assertSame('Miso Midori · 5 kg', $byLabel['5 kg']->getName());
        self::assertSame($family->getProducer()->getId(), $byLabel['5 kg']->getProducer()->getId());

        $crawler = $client->request('GET', $showUrl);
        self::assertSame((string) $bote->getId(), $crawler->filter('#consumer_group_variant_unit option[selected]')->attr('value'));
        self::assertSame('', (string) $crawler->filter('#consumer_group_variant_label')->attr('value'));
        self::assertCount(0, $crawler->filter('#consumer_group_variant_currentLabel'), 'En el artículo no se pide la etiqueta de la que ya existe.');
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
        $familyId = $this->familia('Camiseta CSA', ['Azul'])->getId();
        $showUrl = '/gestion/consumer-group/families/' . $familyId;

        $this->anadirVariante($client, $showUrl, ['label' => 'Roja', 'unit' => (string) $unit->getId()], $this->sampleImage());

        self::assertResponseRedirects($showUrl);
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $variant = $em->find(ConsumerGroupProductFamily::class, $familyId)->getVariants()
            ->filter(static fn (ConsumerGroupProduct $v): bool => 'Roja' === $v->getVariantLabel())->first();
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

    public function testElCatalogoDelProductorAgrupaLasVariantesBajoSuFamilia(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $em = self::getContainer()->get('doctrine')->getManager();

        $producer = (new Producer())->setName('Merch ' . uniqid());
        $family = (new ConsumerGroupProductFamily())->setProducer($producer)->setName('Camiseta CSA');
        $small = (new ConsumerGroupProduct())->setUnit($this->unidad());
        $large = (new ConsumerGroupProduct())->setUnit($this->unidad());
        $family->addVariant($small, 'S');
        $family->addVariant($large, 'L');
        $loose = (new ConsumerGroupProduct())->setName('Delantal suelto')->setUnit($this->unidad());
        $producer->addProduct($loose);
        foreach ([$producer, $family, $small, $large, $loose] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        // Sin esto el productor conserva en memoria solo el producto que se le añadió a mano,
        // y la página no vería las variantes que nacieron de la familia.
        $em->clear();

        $crawler = $client->request('GET', '/gestion/consumer-group/producers/' . $producer->getId());

        self::assertResponseIsSuccessful();
        $header = $crawler->filter('tr.cg-family-row');
        self::assertCount(1, $header, 'Una cabecera por familia, no una por variante.');
        self::assertStringContainsString('Camiseta CSA', $header->text());
        self::assertStringContainsString('2 variantes', $header->text());

        $links = $crawler->filter('a.cg-cat-row__link')->each(static fn ($link): string => trim($link->text()));
        self::assertContains('S', $links, 'La variante se rotula solo con su etiqueta.');
        self::assertContains('L', $links);
        self::assertNotContains('Camiseta CSA · S', $links, 'El nombre de la familia ya está en la cabecera.');
        self::assertContains('Delantal suelto', $links, 'Lo que no tiene familia sale suelto, con su nombre.');
    }

    /**
     * Rellena y envía el formulario «Añadir variante» de una ficha (producto o artículo).
     *
     * @param array<string, string|bool> $values campos de ConsumerGroupVariantType
     */
    private function anadirVariante(KernelBrowser $client, string $pageUrl, array $values, ?string $photoPath = null): void
    {
        $crawler = $client->request('GET', $pageUrl);
        $form = $crawler->filter('form[action$="/variants"]')->form();
        if (isset($values['currentLabel'])) {
            $form['consumer_group_variant[currentLabel]'] = (string) $values['currentLabel'];
        }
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
     * Da de alta un producto suelto por el formulario normal, con una foto, y
     * devuelve su id.
     */
    private function productoConFoto(KernelBrowser $client, string $name, ?string $description, ConsumerGroupUnit $unit): int
    {
        $producer = $this->productor();
        $url = '/gestion/consumer-group/producers/' . $producer->getId() . '/products/new';
        $values = $client->request('GET', $url)->selectButton('Añadir al catálogo')->form()->getPhpValues();
        $values['consumer_group_product']['name'] = $name;
        $values['consumer_group_product']['description'] = (string) $description;
        $values['consumer_group_product']['unit'] = (string) $unit->getId();
        $client->request('POST', $url, $values, [
            'consumer_group_product' => ['photos' => [new UploadedFile($this->sampleImage(), 'a.png', 'image/png', null, true)]],
        ]);
        self::assertResponseRedirects('/gestion/consumer-group/producers/' . $producer->getId());

        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return (int) $em->getRepository(ConsumerGroupProduct::class)->findOneBy(['name' => $name, 'producer' => $producer->getId()])->getId();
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
