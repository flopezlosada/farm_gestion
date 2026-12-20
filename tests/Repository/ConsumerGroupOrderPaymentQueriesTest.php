<?php

namespace App\Tests\Repository;

use App\Entity\ConsumerGroupOrder;
use App\Entity\ConsumerGroupOrderLine;
use App\Entity\ConsumerGroupPaymentMethod;
use App\Entity\ConsumerGroupProduct;
use App\Entity\ConsumerGroupRound;
use App\Entity\ConsumerGroupRoundItem;
use App\Entity\ConsumerGroupUnit;
use App\Entity\Partner;
use App\Entity\PartnerPaymentMethod;
use App\Entity\Producer;
use App\Entity\Remittance;
use App\Repository\ConsumerGroupOrderRepository;
use App\Service\Accounting\Remittance\RemittanceFromConsumerGroup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Las consultas del cobro del grupo de consumo contra la base: qué pedidos van en la
 * remesa de un mes y cuáles se entregan (todo lo confirmado y no cancelado). Rondas en 2097
 * y un productor propio para no cruzarse con nada.
 */
class ConsumerGroupOrderPaymentQueriesTest extends KernelTestCase
{
    private Producer $producer;

    private ConsumerGroupProduct $product;

    /** @var list<Partner> */
    private array $partners = [];

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        $em->createQuery('DELETE FROM App\Entity\ConsumerGroupOrder o WHERE o.round IN (SELECT r.id FROM App\Entity\ConsumerGroupRound r JOIN r.producers rp WHERE rp.id = :p)')->execute(['p' => $this->producer->getId()]);
        $em->createQuery('DELETE FROM App\Entity\ConsumerGroupRound r WHERE :p MEMBER OF r.producers')->execute(['p' => $this->producer->getId()]);
        $em->createQuery('DELETE FROM App\Entity\Remittance r WHERE r.kind = :k AND r.period >= :y')->execute(['k' => Remittance::KIND_CONSUMER_GROUP, 'y' => '2097-01-01']);
        $em->createQuery('DELETE FROM App\Entity\ConsumerGroupProduct p WHERE p.producer = :p')->execute(['p' => $this->producer->getId()]);
        $em->createQuery('DELETE FROM App\Entity\Producer p WHERE p.id = :p')->execute(['p' => $this->producer->getId()]);
        $em->createQuery('DELETE FROM App\Entity\Partner p WHERE p.id IN (:ids)')->execute(['ids' => array_map(static fn (Partner $p): ?int => $p->getId(), $this->partners)]);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        $this->producer = (new Producer())->setName('Huerta Cobro ' . uniqid());
        $unit = $this->em()->getRepository(ConsumerGroupUnit::class)->findOneBy(['name' => 'kg']) ?? (new ConsumerGroupUnit())->setName('kg');
        $this->product = (new ConsumerGroupProduct())->setName('Naranjas')->setUnit($unit);
        $this->producer->addProduct($this->product);
        $this->em()->persist($unit);
        $this->em()->persist($this->producer);
        $this->em()->persist($this->product);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function repo(): ConsumerGroupOrderRepository
    {
        return static::getContainer()->get(ConsumerGroupOrderRepository::class);
    }

    /** Una socia; con mandato completo si se dice (referencia única: la base no deja repetirla). */
    private function partner(string $name, bool $mandate, PartnerPaymentMethod $method = PartnerPaymentMethod::Receipt): Partner
    {
        $partner = (new Partner())->setname($name)->setSurname('Cobro ' . uniqid())->setPaymentMethod($method);
        if ($mandate) {
            $partner->setIban('ES91 2100 0418 4502 0005 1332')
                ->setMandateReference('CGTEST ' . uniqid())
                ->setMandateSignedOn(new \DateTimeImmutable('2022-11-01'));
        }
        $this->em()->persist($partner);
        $this->partners[] = $partner;

        return $partner;
    }

    private function round(string $delivery, bool $confirmed = true, int $status = ConsumerGroupRound::STATUS_CONFIRMED): ConsumerGroupRound
    {
        $round = (new ConsumerGroupRound())->setStatus($status);
        $round->setTitle('Ronda cobro ' . $delivery)->addProducer($this->producer)
            ->setOrdersCloseAt(new \DateTime($delivery . ' -3 days'))
            ->setDeliveryDate(new \DateTime($delivery));
        $round->setConfirmed($confirmed);
        $round->addItem(new ConsumerGroupRoundItem($round, $this->product, '2.50'));
        $this->em()->persist($round);

        return $round;
    }

    private function order(ConsumerGroupRound $round, Partner $partner): ConsumerGroupOrder
    {
        // Con algo pedido: un pedido vacío suma 0 € y no lleva recibo.
        $order = new ConsumerGroupOrder($round, $partner);
        $order->addLine(new ConsumerGroupOrderLine($order, $round->getItems()->first(), '4'));
        $this->em()->persist($order);

        return $order;
    }

    /**
     * Cada remesa cobra sólo las rondas que se eligen: nada de lo atrasado de otras. Y de
     * ellas, sólo lo que se puede cobrar por recibo.
     */
    public function testLaRemesaLlevaSoloLoQueSePuedeCobrarPorReciboDeLasRondasElegidas(): void
    {
        $ana = $this->partner('Ana', true);
        $bea = $this->partner('Bea', false);
        $cris = $this->partner('Cris', true, PartnerPaymentMethod::Transfer);
        $dani = $this->partner('Dani', true);
        $march = $this->round('2097-03-10');
        $february = $this->round('2097-02-10');
        $open = $this->round('2097-03-12', false, ConsumerGroupRound::STATUS_OPEN);
        $cancelled = $this->round('2097-03-15', true, ConsumerGroupRound::STATUS_CANCELLED);
        $anaMarch = $this->order($march, $ana);
        $anaFebruary = $this->order($february, $ana);
        $this->order($open, $ana);
        $this->order($cancelled, $ana);
        $this->order($march, $bea);
        $this->order($march, $cris);
        $this->order($march, $dani)->markPaid(ConsumerGroupPaymentMethod::Cash);
        $this->em()->flush();
        $ids = static fn (array $orders): array => array_map(static fn (ConsumerGroupOrder $o): ?int => $o->getId(), $orders);

        $this->assertSame([$anaMarch->getId()], $ids($this->repo()->findToChargeByReceiptInRounds([$march->getId()])), 'Febrero, que sigue sin cobrar, no entra: no se eligió.');
        $this->assertSame([$anaFebruary->getId(), $anaMarch->getId()], $ids($this->repo()->findToChargeByReceiptInRounds([$march->getId(), $february->getId()])), 'Varias rondas: ordenadas por socia y fecha de entrega.');
        $this->assertSame([], $this->repo()->findToChargeByReceiptInRounds([$open->getId(), $cancelled->getId()]), 'Ni una ronda sin confirmar ni una cancelada.');
        $this->assertSame([], $this->repo()->findToChargeByReceiptInRounds([]));
    }

    public function testSeOfrecenLasRondasConAlgoQueCobrarPorRecibo(): void
    {
        $ana = $this->partner('Ana', true);
        $bea = $this->partner('Bea', true);
        $cris = $this->partner('Cris', false);
        $march = $this->round('2097-03-10');
        $paid = $this->round('2097-03-17');
        $noReceipt = $this->round('2097-03-24');
        $this->order($march, $ana);
        $this->order($march, $bea);
        $this->order($paid, $ana)->markPaid(ConsumerGroupPaymentMethod::Cash);
        $this->order($noReceipt, $cris);
        $this->em()->flush();

        $counts = [];
        foreach ($this->repo()->findRoundsToChargeByReceipt() as $row) {
            if (\in_array($row['round']->getId(), [$march->getId(), $paid->getId(), $noReceipt->getId()], true)) {
                $counts[$row['round']->getId()] = $row['orders'];
            }
        }

        $this->assertSame([$march->getId() => 2], $counts, 'Sólo la ronda con pedidos sin pagar y con recibo posible, con su número de socias.');
    }

    public function testUnPedidoQueYaVaEnUnReciboNoVuelveAEntrar(): void
    {
        $ana = $this->partner('Ana', true);
        $march = $this->round('2097-03-10');
        $anaMarch = $this->order($march, $ana);
        $this->em()->flush();

        $remittance = (new RemittanceFromConsumerGroup())->build(new \DateTimeImmutable('2097-03-01'), $this->repo()->findToChargeByReceiptInRounds([$march->getId()]), null);
        $this->em()->persist($remittance);
        // Una socia que se apunta después del borrador no va en él.
        $late = $this->order($march, $this->partner('Eva', true));
        $this->em()->flush();

        $this->assertSame([$late->getId()], array_map(static fn (ConsumerGroupOrder $o): ?int => $o->getId(), $this->repo()->findToChargeByReceiptInRounds([$march->getId()])));
        $this->assertSame([$anaMarch->getId()], array_map(static fn (ConsumerGroupOrder $o): ?int => $o->getId(), $this->repo()->findInRemittance($remittance)));
    }

    public function testTirarElBorradorDejaElPedidoParaLaSiguiente(): void
    {
        $ana = $this->partner('Ana', true);
        $march = $this->round('2097-03-10');
        $anaMarch = $this->order($march, $ana);
        $this->em()->flush();
        $remittance = (new RemittanceFromConsumerGroup())->build(new \DateTimeImmutable('2097-03-01'), [$anaMarch], null);
        $this->em()->persist($remittance);
        $this->em()->flush();

        $this->em()->remove($remittance);
        $this->em()->flush();
        $this->em()->clear();

        $this->assertNull($this->repo()->find($anaMarch->getId())->getRemittanceLine(), 'La base suelta el enlace (ON DELETE SET NULL).');
        $this->assertCount(1, $this->repo()->findToChargeByReceiptInRounds([$march->getId()]));
    }

    public function testSeEntregaTodoLoConfirmadoEsteOnoPagado(): void
    {
        $ana = $this->partner('Ana', true);
        $bea = $this->partner('Bea', false);
        $this->order($this->round('2097-03-10'), $ana);
        $beaOrder = $this->order($this->round('2097-03-17'), $bea);
        $this->em()->flush();
        $from = new \DateTime('2097-01-01');

        $this->assertCount(1, $this->repo()->findDeliverableUpcomingForPartner($ana, $from), 'Con mandato y sin pagar: sí.');
        $this->assertCount(1, $this->repo()->findDeliverableUpcomingForPartner($bea, $from), 'Sin mandato y sin pagar: sí, lo pagará a su manera.');

        $beaOrder->getRound()->setStatus(ConsumerGroupRound::STATUS_CANCELLED);
        $this->em()->flush();

        $this->assertCount(0, $this->repo()->findDeliverableUpcomingForPartner($bea, $from), 'Una ronda cancelada no se entrega.');
    }
}
