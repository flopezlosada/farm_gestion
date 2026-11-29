<?php

namespace App\Tests\Controller;

use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupUnit;
use App\Entity\Image;
use App\Entity\Producer;
use App\Service\AppSettings;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Alta de producto con sus fotos de una vez, alta en serie y duplicado.
 */
class ConsumerGroupProductCreateWithPhotosTest extends AbstractAuthenticatedTest
{
    public function testAltaConFotoYNombreCortoGuardaLaFotoConElNombreDelProducto(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $unit = $this->unidad();

        $crawler = $client->request('GET', '/gestion/consumer-group/producers/' . $producer->getId() . '/products/new');
        $form = $crawler->selectButton('Añadir al catálogo')->form();
        $values = $form->getPhpValues();
        $values['consumer_group_product']['name'] = 'Miel';
        $values['consumer_group_product']['unit'] = (string) $unit->getId();

        $client->request(
            'POST',
            '/gestion/consumer-group/producers/' . $producer->getId() . '/products/new',
            $values,
            ['consumer_group_product' => ['photos' => [
                new UploadedFile($this->sampleImage(), 'a.png', 'image/png', null, true),
                new UploadedFile($this->sampleImage(), 'b.png', 'image/png', null, true),
            ]]],
        );
        self::assertResponseRedirects('/gestion/consumer-group/producers/' . $producer->getId());

        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $product = $em->getRepository(ConsumerGroupProduct::class)->findOneBy(['name' => 'Miel']);
        self::assertNotNull($product);
        $photos = $em->getRepository(Image::class)->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $product->getId());
        self::assertCount(2, $photos);
        self::assertSame('Miel', $photos[0]->getTitle(), 'el título es el nombre del producto, aunque tenga menos de 5 letras');
        self::assertFileExists($photos[0]->getAbsolutePath());
    }

    public function testAltaSinFotosSigueFuncionando(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $unit = $this->unidad();

        $crawler = $client->request('GET', '/gestion/consumer-group/producers/' . $producer->getId() . '/products/new');
        $form = $crawler->selectButton('Añadir al catálogo')->form([
            'consumer_group_product[name]' => 'Queso',
            'consumer_group_product[unit]' => (string) $unit->getId(),
        ]);
        $client->submit($form);

        self::assertResponseRedirects('/gestion/consumer-group/producers/' . $producer->getId());
    }

    public function testGuardarYAnadirOtroConservaCategoriaYUnidad(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $unit = $this->unidad();

        $crawler = $client->request('GET', '/gestion/consumer-group/producers/' . $producer->getId() . '/products/new');
        $form = $crawler->selectButton('Guardar y añadir otro')->form([
            'consumer_group_product[name]' => 'Puerros',
            'consumer_group_product[unit]' => (string) $unit->getId(),
        ]);
        $client->submit($form);

        self::assertResponseRedirects();
        $location = $client->getResponse()->headers->get('Location');
        self::assertStringContainsString('/products/new', $location);
        self::assertStringContainsString('unit=' . $unit->getId(), $location);

        $crawler = $client->followRedirect();
        self::assertSame((string) $unit->getId(), $crawler->filter('select[name="consumer_group_product[unit]"] option[selected]')->attr('value'));
    }

    public function testDuplicarCopiaElProductoYSusFotosEnFicherosPropios(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $unit = $this->unidad();

        $crawler = $client->request('GET', '/gestion/consumer-group/producers/' . $producer->getId() . '/products/new');
        $values = $crawler->selectButton('Añadir al catálogo')->form()->getPhpValues();
        $values['consumer_group_product']['name'] = 'Camiseta';
        $values['consumer_group_product']['unit'] = (string) $unit->getId();
        $client->request('POST', '/gestion/consumer-group/producers/' . $producer->getId() . '/products/new', $values, [
            'consumer_group_product' => ['photos' => [new UploadedFile($this->sampleImage(), 'a.png', 'image/png', null, true)]],
        ]);

        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $original = $em->getRepository(ConsumerGroupProduct::class)->findOneBy(['name' => 'Camiseta']);

        $crawler = $client->request('GET', '/gestion/consumer-group/products/' . $original->getId());
        $token = $crawler->filter('form[action$="/duplicate"] input[name="_token"]')->attr('value');
        $client->request('POST', '/gestion/consumer-group/products/' . $original->getId() . '/duplicate', ['_token' => $token]);

        $em->clear();
        $copy = $em->getRepository(ConsumerGroupProduct::class)->findOneBy(['name' => 'Camiseta (copia)']);
        self::assertNotNull($copy);
        self::assertResponseRedirects('/gestion/consumer-group/products/' . $copy->getId() . '/edit?select=name');

        $originalPhotos = $em->getRepository(Image::class)->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $original->getId());
        $copyPhotos = $em->getRepository(Image::class)->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $copy->getId());
        self::assertCount(1, $copyPhotos);
        self::assertNotSame($originalPhotos[0]->getImage(), $copyPhotos[0]->getImage(), 'cada foto con su fichero: borrar una no puede romper la otra');
        self::assertFileExists($copyPhotos[0]->getAbsolutePath());
        self::assertFileExists($originalPhotos[0]->getAbsolutePath());
    }

    public function testSubirFotoSinTituloEnLaFichaUsaElNombreDelProducto(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $em = self::getContainer()->get('doctrine')->getManager();
        $product = (new ConsumerGroupProduct())->setName('Miel')->setUnit($this->unidad());
        $producer->addProduct($product);
        $em->persist($product);
        $em->flush();

        $showUrl = '/gestion/consumer-group/products/' . $product->getId();
        $crawler = $client->request('GET', $showUrl);
        $token = $crawler->filter('form[action="' . $showUrl . '/photo"] input[name="image[_token]"]')->attr('value');
        $client->request(
            'POST',
            $showUrl . '/photo',
            ['image' => ['title' => '', '_token' => $token]],
            ['image' => ['file' => new UploadedFile($this->sampleImage(), 'foto.png', 'image/png', null, true)]],
        );

        $em->clear();
        $photos = $em->getRepository(Image::class)->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $product->getId());
        self::assertCount(1, $photos);
        self::assertSame('Miel', $photos[0]->getTitle());
    }

    private function unidad(): ConsumerGroupUnit
    {
        $unit = $this->unidadGlobal('kg');
        self::getContainer()->get('doctrine')->getManager()->flush();

        return $unit;
    }

    private function productor(): Producer
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $producer = (new Producer())->setName('Huerta Test ' . uniqid());
        $em->persist($producer);
        $em->flush();

        return $producer;
    }

    private function sampleImage(): string
    {
        $path = sys_get_temp_dir() . '/cg-product-photo-' . bin2hex(random_bytes(4)) . '.png';
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

        return $path;
    }
}
