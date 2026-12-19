<?php
/**
 *
 * User: paco
 * Date: 4/11/14
 * Time: 15:50
 */

namespace App\EventListener;




use ADesigns\CalendarBundle\Event\CalendarEvent;
use App\Entity\Basket;
use App\Entity\BasketDeliveryEntity;
use App\Entity\Node;
use App\Service\Delivery\NodeDeliveryDate;
use App\Entity\CollectEntity;
use App\Entity\CulturalWorkEntity;
use App\Entity\EventEntity;
use Doctrine\ORM\EntityManagerInterface;

use App\Entity\GiftEntity;
use App\Entity\LayEntity;
use App\Entity\MovementEntity;
use App\Entity\PurchaseEntity;
use App\Entity\SaleEntity;
use App\Entity\SeedWorkEntity;
use App\Entity\TaskEntity;

use Symfony\Component\Config\Definition\Exception\Exception;
use Symfony\Component\Routing\RouterInterface;

class CalendarEventListener
{
    private $entityManager;
    private $router;

    public function __construct(
        EntityManagerInterface $entityManager,
        RouterInterface $router,
        private readonly NodeDeliveryDate $nodeDeliveryDate,
    ) {
        $this->entityManager = $entityManager;
        $this->router = $router;
    }

    /**
     * Repartos del rango agrupados por DÍA FÍSICO: cada nodo reparte en su día
     * (Madrid el miércoles, Torremocha el viernes) o en el que le traslade una
     * excepción, y los nodos que coinciden un mismo día salen en un solo evento.
     * Los nodos que no reparten esa semana (cadencia, cancelación) no aparecen.
     *
     * Se buscan cestas con margen de una semana a cada lado porque el día físico
     * puede caer en otro día de la semana que el viernes-ciclo del Basket.
     *
     * @param \DateTimeInterface $from Inicio del rango visible.
     * @param \DateTimeInterface $to   Fin del rango visible.
     * @return list<array{date:\DateTimeImmutable, basketId:int, nodeId:int, nodes:list<string>}>
     *         Por fecha ascendente; basketId/nodeId son los del primer nodo del día (destino del enlace).
     */
    public function nodeDeliveries(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $baskets = $this->entityManager->getRepository(Basket::class)->findBetweenDates(
            \DateTimeImmutable::createFromInterface($from)->modify('-7 days'),
            \DateTimeImmutable::createFromInterface($to)->modify('+7 days'),
        );
        $nodes = $this->entityManager->getRepository(Node::class)->findBy([], ['name' => 'ASC']);
        $fromDay = $from->format('Y-m-d');
        $toDay = $to->format('Y-m-d');

        $byDay = [];
        foreach ($baskets as $basket) {
            foreach ($nodes as $node) {
                $date = $this->nodeDeliveryDate->physicalDateFor($basket, $node);
                $day = $date?->format('Y-m-d');
                if ($day === null || $day < $fromDay || $day > $toDay) {
                    continue;
                }
                $byDay[$day] ??= ['date' => $date, 'basketId' => $basket->getId(), 'nodeId' => $node->getId(), 'nodes' => []];
                $byDay[$day]['nodes'][] = (string) $node->getName();
            }
        }
        ksort($byDay);

        return array_values($byDay);
    }

    public function loadEvents(CalendarEvent $calendarEvent)
    {
        $startDate = $calendarEvent->getStartDatetime();
        $endDate = $calendarEvent->getEndDatetime();

        // The original request so you can get filters from the calendar
        // Use the filter in your query for example

        // load events using your custom logic here,
        // for instance, retrieving events from a repository
        //puesta
        $lay_query = $this->entityManager->getRepository(\App\Entity\Lay::class)
            ->createQueryBuilder('lay_events')
            ->where('lay_events.lay_date BETWEEN :startDate and :endDate')
            ->setParameter('startDate', $startDate->format('Y-m-d'))
            ->setParameter('endDate', $endDate->format('Y-m-d'))
            ->getQuery();
        $layEvents = $lay_query->getResult();

        foreach ($layEvents as $layEvent)
        {
            $lay_eventEntity = new LayEntity($this->router,$layEvent->getId(), $layEvent->__toString(), $layEvent->getLayDate());
            $calendarEvent->addEvent($lay_eventEntity);
        }


        //trabajos culturales
        $culturalwork_query = $this->entityManager->getRepository(\App\Entity\CulturalWork::class)
            ->createQueryBuilder('culturalwork_events')
            ->where('culturalwork_events.date BETWEEN :startDate and :endDate')
            ->setParameter('startDate', $startDate->format('Y-m-d'))
            ->setParameter('endDate', $endDate->format('Y-m-d'))
            ->getQuery();
        $culturalworkEvents = $culturalwork_query->getResult();

        foreach ($culturalworkEvents as $culturalworkEvent)
        {
            $culturalwork_eventEntity = new CulturalWorkEntity($this->router,$culturalworkEvent->getId(), $culturalworkEvent->__toString(), $culturalworkEvent->getDate());
            $calendarEvent->addEvent($culturalwork_eventEntity);
        }

        //siembra y plantación
        $seedwork_query = $this->entityManager->getRepository(\App\Entity\SeedWork::class)
            ->createQueryBuilder('seedwork_events')
            ->where('seedwork_events.real_date BETWEEN :startDate and :endDate')
            ->setParameter('startDate', $startDate->format('Y-m-d'))
            ->setParameter('endDate', $endDate->format('Y-m-d'))
            ->getQuery();
        $seedworkEvents = $seedwork_query->getResult();

        foreach ($seedworkEvents as $seedworkEvent)
        {
            $seedwork_eventEntity = new SeedWorkEntity($this->router,$seedworkEvent->getId(), $seedworkEvent->__toString(), $seedworkEvent->getRealDate());
            $calendarEvent->addEvent($seedwork_eventEntity);
        }


        //eventos
        $query = $this->entityManager->getRepository(\App\Entity\Event::class)
            ->createQueryBuilder('company_events')
            ->where('company_events.start_date BETWEEN :startDate and :endDate')
            ->setParameter('startDate', $startDate->format('Y-m-d H:i:s'))
            ->setParameter('endDate', $endDate->format('Y-m-d H:i:s'))
            ->getQuery();
        $companyEvents = $query->getResult();

        // $companyEvents and $companyEvent in this example
        // represent entities from your database, NOT instances of EventEntity
        // within this bundle.
        //
        // Create EventEntity instances and populate it's properties with data
        // from your own entities/database values.


        foreach ($companyEvents as $companyEvent)
        {
            //echo $companyEvent->getAllDayEvent();
            $eventEntity = new EventEntity($this->router, $companyEvent->getId(), $companyEvent->getTitle(),
                $companyEvent->getStartDate(), $companyEvent->getEndDate(), $companyEvent->getAllDayEvent());
            $calendarEvent->addEvent($eventEntity);
        }

/*
        //recogida
        $collect_query = $this->entityManager->getRepository(\App\Entity\Collect::class)
            ->createQueryBuilder('collect_events')
            ->where('collect_events.collect_date BETWEEN :startDate and :endDate')
            ->setParameter('startDate', $startDate->format('Y-m-d'))
            ->setParameter('endDate', $endDate->format('Y-m-d'))
            ->getQuery();
        $collectEvents = $collect_query->getResult();

        foreach ($collectEvents as $collectEvent)
        {
            $collect_eventEntity = new CollectEntity($this->router, $collectEvent->getId(), $collectEvent->__toString(), $collectEvent->getCollectDate());
            $calendarEvent->addEvent($collect_eventEntity);
        }



        //ventas
        $sale_query = $this->entityManager->getRepository(\App\Entity\Sale::class)
            ->createQueryBuilder('collect_events')
            ->where('collect_events.sale_date BETWEEN :startDate and :endDate')
            ->setParameter('startDate', $startDate->format('Y-m-d'))
            ->setParameter('endDate', $endDate->format('Y-m-d'))
            ->getQuery();
        $saleEvents = $sale_query->getResult();

        foreach ($saleEvents as $saleEvent)
        {
            $sale_eventEntity = new SaleEntity($this->router, $saleEvent->getId(), $saleEvent->__toString(), $saleEvent->getSaleDate());
            $calendarEvent->addEvent($sale_eventEntity);
        }

*/
        //compras
        $purchase_query = $this->entityManager->getRepository(\App\Entity\Purchase::class)
            ->createQueryBuilder('collect_events')
            ->where('collect_events.purchase_date BETWEEN :startDate and :endDate')
            ->setParameter('startDate', $startDate->format('Y-m-d'))
            ->setParameter('endDate', $endDate->format('Y-m-d'))
            ->getQuery();
        $purchaseEvents = $purchase_query->getResult();

        foreach ($purchaseEvents as $purchaseEvent)
        {
            $purchase_eventEntity = new PurchaseEntity($this->router, $purchaseEvent->getId(), $purchaseEvent->__toString(), $purchaseEvent->getPurchaseDate());
            $calendarEvent->addEvent($purchase_eventEntity);
        }

      /*  //regalos
        $gift_query = $this->entityManager->getRepository(\App\Entity\Gift::class)
            ->createQueryBuilder('collect_events')
            ->where('collect_events.gift_date BETWEEN :startDate and :endDate')
            ->setParameter('startDate', $startDate->format('Y-m-d'))
            ->setParameter('endDate', $endDate->format('Y-m-d'))
            ->getQuery();
        $giftEvents = $gift_query->getResult();

        foreach ($giftEvents as $giftEvent)
        {
            $gift_eventEntity = new GiftEntity($this->router, $giftEvent->getId(), $giftEvent->__toString(), $giftEvent->getGiftDate());
            $calendarEvent->addEvent($gift_eventEntity);
        }
*/
        //tareas
        $task_query = $this->entityManager->getRepository(\App\Entity\Task::class)
            ->createQueryBuilder('collect_events')
            ->where('collect_events.expected_date BETWEEN :startDate and :endDate')
            ->setParameter('startDate', $startDate->format('Y-m-d'))
            ->setParameter('endDate', $endDate->format('Y-m-d'))
            ->getQuery();
        $taskEvents = $task_query->getResult();

        foreach ($taskEvents as $taskEvent)
        {
            $task_eventEntity = new TaskEntity($this->router, $taskEvent->getId(), $taskEvent->__toString(), $taskEvent->getExpectedDate());
            $calendarEvent->addEvent($task_eventEntity);
        }

        foreach ($this->nodeDeliveries($startDate, $endDate) as $delivery) {
            $calendarEvent->addEvent(new BasketDeliveryEntity(
                $this->router,
                $delivery['basketId'],
                $delivery['nodeId'],
                'Reparto · ' . implode(', ', $delivery['nodes']),
                \DateTime::createFromImmutable($delivery['date']),
            ));
        }

        //movimientos lotes gallinas
        $movement_query = $this->entityManager->getRepository(\App\Entity\Movement::class)
            ->createQueryBuilder('collect_events')
            ->where('collect_events.date BETWEEN :startDate and :endDate')
            ->setParameter('startDate', $startDate->format('Y-m-d'))
            ->setParameter('endDate', $endDate->format('Y-m-d'))
            ->getQuery();
        $movementEvents = $movement_query->getResult();

        foreach ($movementEvents as $movementEvent)
        {
            $movement_eventEntity = new MovementEntity($this->router, $movementEvent->getId(), $movementEvent->__toString(), $movementEvent->getDate());
            $calendarEvent->addEvent($movement_eventEntity);
        }

    }
}
