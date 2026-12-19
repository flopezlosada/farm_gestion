<?php

namespace App\Tests\EventListener;

use App\Entity\Basket;
use App\Entity\Node;
use App\EventListener\CalendarEventListener;
use App\Repository\BasketRepository;
use App\Service\Delivery\NodeDeliveryDate;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Los repartos del calendario salen por día físico de cada nodo, agrupando los
 * nodos que coinciden un mismo día y omitiendo los que no reparten.
 */
class CalendarEventListenerTest extends TestCase
{
    public function testAgrupaNodosPorDiaFisicoYOmiteLosQueNoReparten(): void
    {
        $madrid = $this->node(1, 'Madrid');
        $cascorro = $this->node(2, 'Cascorro');
        $torremocha = $this->node(3, 'Torremocha');
        $quincenal = $this->node(4, 'Berrueco');
        $basket = $this->basket(10, '2026-06-05');

        $physical = $this->createMock(NodeDeliveryDate::class);
        $physical->method('physicalDateFor')->willReturnCallback(
            static fn (Basket $b, Node $n): ?\DateTimeImmutable => match ($n->getName()) {
                'Madrid', 'Cascorro' => new \DateTimeImmutable('2026-06-03'), // miércoles
                'Torremocha' => new \DateTimeImmutable('2026-06-05'),         // viernes
                default => null,                                              // no reparte esa semana
            }
        );

        $result = $this->listener([$basket], [$madrid, $cascorro, $torremocha, $quincenal], $physical)
            ->nodeDeliveries(new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-06-30'));

        $this->assertCount(2, $result, 'un evento por día, no uno por nodo');
        $this->assertSame('2026-06-03', $result[0]['date']->format('Y-m-d'));
        $this->assertSame(['Madrid', 'Cascorro'], $result[0]['nodes']);
        $this->assertSame(1, $result[0]['nodeId']);
        $this->assertSame(10, $result[0]['basketId']);
        $this->assertSame(['Torremocha'], $result[1]['nodes']);
    }

    public function testDescartaRepartosFueraDelRangoVisible(): void
    {
        $physical = $this->createMock(NodeDeliveryDate::class);
        // Cesta del 1-jun con el nodo trasladado al 31-may: fuera del mes visible.
        $physical->method('physicalDateFor')->willReturn(new \DateTimeImmutable('2026-05-31'));

        $result = $this->listener([$this->basket(11, '2026-06-01')], [$this->node(1, 'Madrid')], $physical)
            ->nodeDeliveries(new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-06-30'));

        $this->assertSame([], $result);
    }

    private function listener(array $baskets, array $nodes, NodeDeliveryDate $physical): CalendarEventListener
    {
        $basketRepo = $this->createMock(BasketRepository::class);
        $basketRepo->method('findBetweenDates')->willReturn($baskets);
        $nodeRepo = $this->createMock(EntityRepository::class);
        $nodeRepo->method('findBy')->willReturn($nodes);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class) => $class === Basket::class ? $basketRepo : $nodeRepo
        );

        return new CalendarEventListener($em, $this->createStub(RouterInterface::class), $physical);
    }

    private function node(int $id, string $name): Node
    {
        $node = $this->createStub(Node::class);
        $node->method('getId')->willReturn($id);
        $node->method('getName')->willReturn($name);

        return $node;
    }

    private function basket(int $id, string $date): Basket
    {
        $basket = $this->createStub(Basket::class);
        $basket->method('getId')->willReturn($id);
        $basket->method('getDate')->willReturn(new \DateTime($date));

        return $basket;
    }
}
