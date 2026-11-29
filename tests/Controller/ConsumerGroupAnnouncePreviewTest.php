<?php

namespace App\Tests\Controller;

use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupRound;
use App\Entity\ConsumerGroupRoundItem;
use App\Entity\Producer;
use App\Service\AppSettings;

/**
 * Vista previa y envío de prueba del correo de «pedido abierto» de un pedido.
 *
 * Lo que se protege: que la comisión vea ESTE pedido, con el aspecto real del
 * correo, antes de avisar a toda la asociación, y que la prueba no cuente como
 * aviso.
 */
class ConsumerGroupAnnouncePreviewTest extends AbstractAuthenticatedTest
{
    public function testLaVistaPreviaMuestraElPedidoYSusProductos(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $round = $this->borrador();

        $client->request('GET', '/gestion/consumer-group/' . $round->getId() . '/announce/preview');

        self::assertResponseIsSuccessful();
        $html = $client->getResponse()->getContent();
        self::assertStringContainsString('Ronda de la vista previa', $html);
        self::assertStringContainsString('Naranjas', $html);
        self::assertStringContainsString('Apúntate aquí', $html);
        self::assertStringNotContainsString('cid:', $html, 'Las imágenes incrustadas se pintan como data: en el navegador.');
        self::assertNull($this->reload($round)->getAnnouncedAt(), 'Mirar la vista previa no es avisar.');
    }

    public function testEnviarmeUnaPruebaMandaUnCorreoYNoMarcaElAviso(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $round = $this->borrador();

        $crawler = $client->request('GET', '/gestion/consumer-group/' . $round->getId() . '/announce');
        $token = $crawler->filter('form[action$="/announce/test"] input[name="_token"]')->attr('value');
        $client->request('POST', '/gestion/consumer-group/' . $round->getId() . '/announce/test', ['_token' => $token]);

        self::assertResponseRedirects('/gestion/consumer-group/' . $round->getId());
        self::assertEmailCount(1);
        self::assertEmailSubjectContains(self::getMailerMessage(), '[Prueba] Pedido abierto: Ronda de la vista previa');
        self::assertNull($this->reload($round)->getAnnouncedAt(), 'Una prueba no deja constancia de aviso.');
    }

    public function testLaPruebaExigeTokenValido(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_GRUPO_CONSUMO, true);
        $round = $this->borrador();

        $client->request('POST', '/gestion/consumer-group/' . $round->getId() . '/announce/test', ['_token' => 'falso']);

        self::assertEmailCount(0);
    }

    /**
     * Un borrador con un producto, como el que deja la pantalla de crear pedido.
     */
    private function borrador(): ConsumerGroupRound
    {
        $em = self::getContainer()->get('doctrine')->getManager();

        $producer = (new Producer())->setName('Huerta Test ' . uniqid());
        $naranjas = (new ConsumerGroupProduct())->setName('Naranjas')->setUnit($this->unidadGlobal('kg'));
        $producer->addProduct($naranjas);

        $round = new ConsumerGroupRound();
        $round->setTitle('Ronda de la vista previa')->addProducer($producer)->setOrdersCloseAt(new \DateTime('+5 days'))
            ->setMinimumType(ConsumerGroupRound::MINIMUM_TYPE_NONE);
        $item = new ConsumerGroupRoundItem($round, $naranjas, '2.50');
        $round->addItem($item);

        $em->persist($producer);
        $em->persist($naranjas);
        $em->persist($round);
        $em->persist($item);
        $em->flush();

        return $round;
    }

    /**
     * Relee el pedido de la base: lo que importa es lo que quedó guardado.
     */
    private function reload(ConsumerGroupRound $round): ConsumerGroupRound
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(ConsumerGroupRound::class)->find($round->getId());
    }
}
