<?php

namespace App\Tests\Service\ConsumerGroup;

use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupProductFamily;
use App\Entity\ConsumerGroupUnit;
use App\Entity\ConsumerGroupRound;
use App\Entity\ConsumerGroupRoundItem;
use App\Entity\Notification;
use App\Entity\Partner;
use App\Entity\Producer;
use App\Entity\User;
use App\Repository\PartnerRepository;
use App\Repository\PushSubscriptionRepository;
use App\Repository\UserRepository;
use App\Security\PartnerAccessPolicy;
use App\Service\AppSettings;
use App\Service\ConsumerGroup\ConsumerGroupEmailPhotos;
use App\Service\ConsumerGroup\ConsumerGroupAnnouncer;
use App\Service\Cron\EffectLedger;
use App\Service\Notification\NotificationInbox;
use App\Service\Notification\NotificationLink;
use App\Service\Notification\NotificationPreferences;
use App\Service\Notification\NotificationTopic;
use App\Service\Push\PushSender;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Unit test del aviso de apertura de un pedido del grupo de consumo.
 *
 * Lo que se protege aquí es lo que decide si el módulo sirve para algo: que el
 * aviso salga por las tres vías, que respete lo que cada socix ha silenciado,
 * que el interruptor general de correo no tumbe también la bandeja y el móvil, y
 * que no se pueda repetir sin pedirlo.
 */
class ConsumerGroupAnnouncerTest extends TestCase
{
    private ConsumerGroupRound $round;

    /** @var list<Partner> */
    private array $active = [];

    protected function setUp(): void
    {
        $producer = new Producer();
        $round = new ConsumerGroupRound();
        $round->addProducer($producer);
        $round->setStatus(ConsumerGroupRound::STATUS_OPEN);
        $round->setTitle('Aceite de la cooperativa');
        // Relativa y no absoluta: con una fecha escrita a mano, el día que pasara
        // el plazo estos tests se pondrían rojos solos —y por un motivo que no
        // tiene nada que ver con lo que comprueban—.
        $round->setOrdersCloseAt(new \DateTime('+10 days'));

        $product = (new ConsumerGroupProduct())->setName('Aceite')->setUnit((new ConsumerGroupUnit())->setName('garrafa de 5 L'));
        $producer->addProduct($product);
        $round->addItem(new ConsumerGroupRoundItem($round, $product, '25.00'));

        $this->round = $round;
        $this->active = [$this->partner('una@example.com'), $this->partner('otra@example.com')];
    }

    public function testNoSeAvisaDeUnPedidoSinProductos(): void
    {
        $round = new ConsumerGroupRound();
        $round->addProducer(new Producer());

        self::assertFalse($this->announcer()->canAnnounce($round));
    }

    public function testNoSeAvisaDeUnBorrador(): void
    {
        // Un borrador se avisa abriéndolo, no con el botón de avisar: si no, el
        // aviso mandaría a la gente a un pedido que todavía no ve.
        $this->round->setStatus(ConsumerGroupRound::STATUS_DRAFT);

        self::assertFalse($this->announcer()->canAnnounce($this->round));
    }

    public function testNoSeAvisaDeUnPedidoQueYaNoAdmiteApuntes(): void
    {
        $this->round->setStatus(ConsumerGroupRound::STATUS_CLOSED);

        self::assertFalse($this->announcer()->canAnnounce($this->round));
    }

    public function testAvisaPorLasTresViasYDejaConstanciaEnElPedido(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('send');

        $push = $this->createMock(PushSender::class);
        $push->expects(self::once())->method('sendToMany')->willReturn(2);

        $inbox = $this->createMock(NotificationInbox::class);
        $inbox->expects(self::once())->method('deliver')
            ->with(self::anything(), Notification::KIND_CONSUMER_GROUP_OPEN)
            ->willReturn(2);

        $result = $this->announcer(mailer: $mailer, push: $push, inbox: $inbox)->announce($this->round);

        self::assertSame(['inbox' => 2, 'email' => 2, 'push' => 2], $result);
        self::assertNotNull($this->round->getAnnouncedAt(), 'El pedido tiene que quedar marcado como avisado.');
    }

    public function testConElCorreoApagadoSiguenSaliendoLaBandejaYElMovil(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');

        $push = $this->createMock(PushSender::class);
        $push->expects(self::once())->method('sendToMany')->willReturn(2);

        $result = $this->announcer(mailer: $mailer, push: $push, emailEnabled: false)->announce($this->round);

        self::assertSame(0, $result['email']);
        self::assertSame(2, $result['push']);
    }

    public function testNoSeEscribeAQuienHaSilenciadoElTema(): void
    {
        // Silenciado el correo, no el móvil: son dos listas distintas a propósito.
        $preferences = $this->createMock(NotificationPreferences::class);
        $preferences->method('filter')->willReturnCallback(
            fn (array $partners, string $topic, string $channel): array => NotificationTopic::CHANNEL_EMAIL === $channel ? [] : $partners
        );

        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');

        $push = $this->createMock(PushSender::class);
        $push->expects(self::once())->method('sendToMany')->willReturn(2);

        $result = $this->announcer(mailer: $mailer, push: $push, preferences: $preferences)->announce($this->round);

        self::assertSame(0, $result['email']);
        self::assertSame(2, $result['push']);
    }

    public function testUnCorreoQueFallaNoAbortaElResto(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $calls = 0;
        $mailer->expects(self::exactly(2))->method('send')->willReturnCallback(function () use (&$calls): void {
            if (1 === ++$calls) {
                throw new TransportException('SMTP caído');
            }
        });

        $result = $this->announcer(mailer: $mailer)->announce($this->round);

        self::assertSame(1, $result['email'], 'El segundo correo tiene que salir aunque el primero falle.');
    }

    public function testLoQueYaConstaEnviadoNoSeRepite(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');

        // Un ledger que dice "esto ya se emitió": ni ejecuta el efecto ni lo cuenta.
        $ledger = $this->createMock(EffectLedger::class);
        $ledger->method('once')->willReturn(false);

        $result = $this->announcer(mailer: $mailer, ledger: $ledger)->announce($this->round);

        self::assertSame(['inbox' => 0, 'email' => 0, 'push' => 0], $result);
    }

    /**
     * La fecha de negocio del apunte es la de CREACIÓN del pedido y no la de hoy.
     *
     * Forma parte de la clave del registro de efectos: con la de hoy, el mismo
     * aviso del mismo pedido se podría mandar entero otra vez mañana, que es
     * justo lo que el registro tiene que impedir.
     */
    public function testElApunteSeFechaConLaCreacionDelPedidoYNoConHoy(): void
    {
        $created = new \DateTime('2026-09-01 10:00');
        $this->setCreated($this->round, $created);

        $seen = [];
        $ledger = $this->createMock(EffectLedger::class);
        $ledger->method('once')->willReturnCallback(
            function (string $kind, string $reference, \DateTimeInterface $occurredOn) use (&$seen): bool {
                $seen[] = $occurredOn->format('Y-m-d');

                return true;
            }
        );

        $this->announcer(ledger: $ledger)->announce($this->round);

        self::assertNotEmpty($seen);
        self::assertSame(['2026-09-01'], array_values(array_unique($seen)));
    }

    /**
     * El correo es un boletín corto: lista sólo los primeros productos y dice
     * cuántos quedan fuera, para que el botón no se vaya fuera de la pantalla.
     */
    public function testElCorreoListaSoloLosPrimerosProductos(): void
    {
        $extra = ConsumerGroupAnnouncer::EMAIL_ITEMS + 2;
        $producer = $this->round->getProducers()->first();
        for ($i = 1; $i < $extra; ++$i) {
            $product = (new ConsumerGroupProduct())->setName('Producto ' . $i)->setUnit((new ConsumerGroupUnit())->setName('kg'));
            $producer->addProduct($product);
            $this->round->addItem(new ConsumerGroupRoundItem($this->round, $product, '3.00'));
        }

        $list = ConsumerGroupAnnouncer::emailItems($this->round);

        self::assertCount(ConsumerGroupAnnouncer::EMAIL_ITEMS, $list['items']);
        self::assertSame(2, $list['more_items']);
    }

    /**
     * Las variantes de un artículo ocupan una sola línea, con su número y el
     * precio más bajo; un producto suelto sigue saliendo como siempre.
     */
    public function testLasVariantesSalenAgrupadasEnUnaLinea(): void
    {
        $producer = $this->round->getProducers()->first();
        $unit = (new ConsumerGroupUnit())->setName('unidad');
        $family = (new ConsumerGroupProductFamily())->setName('Camiseta CSA')->setProducer($producer);
        $loose = (new ConsumerGroupProduct())->setName('Aceite')->setUnit($unit);
        $producer->addProduct($loose);
        $this->round->addItem(new ConsumerGroupRoundItem($this->round, $loose, '9.00'));
        foreach ([['Roja / S', '12.00'], ['Roja / M', '12.00'], ['Azul / L', '14.50']] as [$label, $price]) {
            $variant = (new ConsumerGroupProduct())->setUnit($unit);
            $family->addVariant($variant, $label);
            $producer->addProduct($variant);
            $this->round->addItem(new ConsumerGroupRoundItem($this->round, $variant, $price));
        }

        $lines = ConsumerGroupAnnouncer::emailItems($this->round)['items'];
        $camiseta = array_values(array_filter($lines, static fn (array $l): bool => 'Camiseta CSA' === $l['name']));

        self::assertCount(1, $camiseta, 'tres variantes, una línea');
        self::assertSame(3, $camiseta[0]['variants']);
        self::assertSame('12.00', $camiseta[0]['price']);
        self::assertTrue($camiseta[0]['from'], 'precios distintos: «desde»');
        self::assertSame(1, array_values(array_filter($lines, static fn (array $l): bool => 'Camiseta CSA' !== $l['name']))[0]['variants'], 'lo suelto no se marca como variantes');
    }

    /**
     * El correo lleva la portada incrustada que le da el servicio de fotos, y la
     * pasa a la plantilla junto con los enlaces.
     */
    public function testElCorreoLlevaLaPortadaIncrustada(): void
    {
        $photos = $this->createMock(ConsumerGroupEmailPhotos::class);
        $photos->expects(self::once())->method('embedCover')->willReturn('cid:portada-9.jpg');

        $email = $this->announcer(photos: $photos)->openEmail($this->round, $this->active[0], 'una@example.com', 'https://x/pedido', 'https://x/avisos');

        $context = $email->getContext();
        self::assertSame('cid:portada-9.jpg', $context['cover']);
        self::assertSame('https://x/pedido', $context['url']);
        self::assertTrue($context['can_act']);
        self::assertSame('Pedido abierto: Aceite de la cooperativa', $email->getSubject());
    }

    /**
     * Un pedido sin foto en ningún producto sale igual: sin portada, no sin correo.
     */
    public function testElCorreoSaleSinPortadaSiNoHayFotos(): void
    {
        $email = $this->announcer()->openEmail($this->round, $this->active[0], 'una@example.com', 'https://x/pedido', 'https://x/avisos');

        self::assertNull($email->getContext()['cover']);
    }

    /**
     * Un socix de prueba con correo.
     */
    private function partner(string $email): Partner
    {
        return (new Partner())->setEmail($email);
    }

    /**
     * Fija la fecha de creación, que en producción rellena Gedmo al persistir y
     * aquí no tiene setter propio (no es un dato que nadie deba poder cambiar).
     */
    private function setCreated(ConsumerGroupRound $round, \DateTime $created): void
    {
        $property = new \ReflectionProperty(ConsumerGroupRound::class, 'created');
        $property->setAccessible(true);
        $property->setValue($round, $created);
    }

    /**
     * El announcer con todo mockeado y valores por defecto razonables: correo
     * encendido, nadie silenciado, y un ledger que deja pasar todos los efectos.
     */
    private function announcer(
        ?MailerInterface $mailer = null,
        ?PushSender $push = null,
        ?NotificationInbox $inbox = null,
        ?NotificationPreferences $preferences = null,
        ?EffectLedger $ledger = null,
        bool $emailEnabled = true,
        ?ConsumerGroupEmailPhotos $photos = null,
    ): ConsumerGroupAnnouncer {
        $partners = $this->createMock(PartnerRepository::class);
        $partners->method('findActiveMembers')->willReturn($this->active);
        $partners->method('findActiveMembersWithEmail')->willReturn($this->active);

        $users = $this->createMock(UserRepository::class);
        $users->method('findByPartners')->willReturnCallback(
            static fn (array $list): array => array_map(static fn (): User => new User(), $list)
        );

        if (null === $preferences) {
            $preferences = $this->createMock(NotificationPreferences::class);
            $preferences->method('filter')->willReturnCallback(static fn (array $list): array => $list);
        }

        if (null === $ledger) {
            $ledger = $this->createMock(EffectLedger::class);
            $ledger->method('once')->willReturnCallback(
                static function (string $kind, string $reference, \DateTimeInterface $on, callable $effect): bool {
                    $effect();

                    return true;
                }
            );
        }

        $settings = $this->createMock(AppSettings::class);
        $settings->method('getBool')->willReturn($emailEnabled);

        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://csa-vega.example/panel/consumer-group');

        $accessPolicy = $this->createMock(PartnerAccessPolicy::class);
        $accessPolicy->method('canUseActionLinks')->willReturn(true);

        return new ConsumerGroupAnnouncer(
            $partners,
            $users,
            $inbox ?? $this->createMock(NotificationInbox::class),
            $this->createMock(NotificationLink::class),
            $preferences,
            $push ?? $this->createMock(PushSender::class),
            $this->createMock(PushSubscriptionRepository::class),
            $ledger,
            $this->createMock(EntityManagerInterface::class),
            $mailer ?? $this->createMock(MailerInterface::class),
            $settings,
            $accessPolicy,
            $urls,
            $photos ?? $this->createMock(ConsumerGroupEmailPhotos::class),
            $this->createMock(LoggerInterface::class),
        );
    }
}
