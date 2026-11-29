<?php

namespace App\Tests\Controller;

use App\Entity\ConsumerGroupCategory;
use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupUnit;
use App\Entity\Image;
use App\Entity\Producer;
use App\Service\AppSettings;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Alta en lote de productos: una fila por foto con su nombre, categoría y unidad.
 */
class ConsumerGroupProductBulkTest extends AbstractAuthenticatedTest
{
    public function testCreaUnProductoPorFilaConSuFotoYSuCategoria(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $unit = $this->unidadGlobal('kg');
        $category = (new ConsumerGroupCategory())->setName('Verdura ' . uniqid());
        self::getContainer()->get('doctrine')->getManager()->persist($category);
        self::getContainer()->get('doctrine')->getManager()->flush();
        $url = '/gestion/consumer-group/producers/' . $producer->getId() . '/products/bulk';

        $token = $client->request('GET', $url)->filter('input[name="_token"]')->attr('value');
        $client->request('POST', $url, [
            '_token' => $token,
            'rows'   => [
                3 => ['name' => 'Tomates cherry', 'category' => (string) $category->getId(), 'unit' => (string) $unit->getId()],
                7 => ['name' => 'Miel de lote', 'category' => '', 'unit' => (string) $unit->getId()],
            ],
        ], [
            'rows' => [
                3 => ['photo' => new UploadedFile($this->sampleImage(), 'a.png', 'image/png', null, true)],
                7 => ['photo' => new UploadedFile($this->sampleImage(), 'b.png', 'image/png', null, true)],
            ],
        ]);

        self::assertResponseRedirects('/gestion/consumer-group/producers/' . $producer->getId());
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $tomates = $em->getRepository(ConsumerGroupProduct::class)->findOneBy(['name' => 'Tomates cherry']);
        $miel = $em->getRepository(ConsumerGroupProduct::class)->findOneBy(['name' => 'Miel de lote']);
        self::assertSame($category->getId(), $tomates->getCategory()->getId());
        self::assertNull($miel->getCategory(), 'categoría vacía = sin categoría');
        $photos = $em->getRepository(Image::class)->findForObject(ConsumerGroupProduct::OBJECT_CLASS, $miel->getId());
        self::assertCount(1, $photos, 'cada foto cuelga de SU fila aunque los índices no sean correlativos');
        self::assertSame('Miel de lote', $photos[0]->getTitle());
    }

    public function testFilaSinNombreNoSeGuardaPeroLasValidasSi(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $unit = $this->unidadGlobal('kg');
        $url = '/gestion/consumer-group/producers/' . $producer->getId() . '/products/bulk';

        $token = $client->request('GET', $url)->filter('input[name="_token"]')->attr('value');
        $client->request('POST', $url, [
            '_token' => $token,
            'rows'   => [
                0 => ['name' => '  ', 'category' => '', 'unit' => (string) $unit->getId()],
                1 => ['name' => 'Queso de lote', 'unit' => (string) $unit->getId()],
                2 => ['name' => 'Sin unidad', 'category' => '', 'unit' => ''],
            ],
        ]);

        self::assertResponseRedirects($url, null, 'con errores se vuelve a la pantalla de lote');
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        self::assertNotNull($em->getRepository(ConsumerGroupProduct::class)->findOneBy(['name' => 'Queso de lote']), 'la fila sin foto también vale');
        self::assertNull($em->getRepository(ConsumerGroupProduct::class)->findOneBy(['name' => 'Sin unidad']));
    }

    public function testTokenInvalidoNoCreaNada(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $unit = $this->unidadGlobal('kg');
        $url = '/gestion/consumer-group/producers/' . $producer->getId() . '/products/bulk';

        $client->request('POST', $url, ['_token' => 'falso', 'rows' => [0 => ['name' => 'Fantasma', 'unit' => (string) $unit->getId()]]]);

        self::assertResponseRedirects($url);
        $em = self::getContainer()->get('doctrine')->getManager();
        self::assertNull($em->getRepository(ConsumerGroupProduct::class)->findOneBy(['name' => 'Fantasma']));
    }

    public function testNoCreaMasFilasQueElTope(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $producer = $this->productor();
        $unit = $this->unidadGlobal('kg');
        $url = '/gestion/consumer-group/producers/' . $producer->getId() . '/products/bulk';

        $token = $client->request('GET', $url)->filter('input[name="_token"]')->attr('value');
        $rows = [];
        for ($i = 0; $i < 25; ++$i) {
            $rows[$i] = ['name' => 'Producto ' . $i, 'unit' => (string) $unit->getId()];
        }
        $client->request('POST', $url, ['_token' => $token, 'rows' => $rows]);

        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        self::assertCount(20, $em->getRepository(ConsumerGroupProduct::class)->findBy(['producer' => $producer->getId()]));
    }

    private function productor(): Producer
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $producer = (new Producer())->setName('Huerta Lote ' . uniqid());
        $em->persist($producer);
        $em->flush();

        return $producer;
    }

    private function sampleImage(): string
    {
        $path = sys_get_temp_dir() . '/cg-bulk-photo-' . bin2hex(random_bytes(4)) . '.png';
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

        return $path;
    }
}
