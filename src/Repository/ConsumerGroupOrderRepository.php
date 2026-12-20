<?php

namespace App\Repository;

use App\Entity\ConsumerGroupOrder;
use App\Entity\ConsumerGroupRound;
use App\Entity\Node;
use App\Entity\Partner;
use App\Entity\PartnerPaymentMethod;
use App\Entity\Remittance;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Pedidos de las socias en las rondas del grupo de consumo.
 *
 * @extends ServiceEntityRepository<ConsumerGroupOrder>
 */
class ConsumerGroupOrderRepository extends ServiceEntityRepository
{
    /**
     * Socias a las que se les puede pasar recibo: pagan por recibo y tienen el mandato
     * completo. Es la parte DQL de {@see ConsumerGroupOrder::willBeChargedByReceipt()}.
     * Necesita el alias `p` del socix.
     */
    private const RECEIPT_CHARGEABLE = "(p.paymentMethod = '" . PartnerPaymentMethod::Receipt->value . "'"
        . ' AND p.mandateReference IS NOT NULL AND p.mandateSignedOn IS NOT NULL AND p.iban IS NOT NULL)';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConsumerGroupOrder::class);
    }

    /**
     * El pedido de la familia de una socia en una ronda, o null si nadie de ella se ha
     * apuntado. Lo usa el panel para crear o editar (upsert) sin duplicar (respeta el
     * unique). Busca por quien encabeza la familia porque es a su nombre como se
     * guarda el pedido ({@see ConsumerGroupOrder::setPartner()}).
     */
    public function findOneByRoundAndPartner(ConsumerGroupRound $round, Partner $partner): ?ConsumerGroupOrder
    {
        return $this->findOneBy(['round' => $round, 'partner' => $partner->getFamilyHead()]);
    }

    /**
     * Ids de las cabezas de familia con algo pedido en la ronda, en UNA consulta. Un
     * pedido sin ninguna línea con cantidad cuenta como no haber pedido
     * ({@see ConsumerGroupOrder::isEmpty()}). Lo usa el recordatorio previo al cierre
     * para no mirar los pedidos uno a uno.
     *
     * @return array<int, true> mapa id de la cabeza de familia => true
     */
    public function orderedFamilyHeadIds(ConsumerGroupRound $round): array
    {
        $ids = $this->createQueryBuilder('o')
            ->select('DISTINCT IDENTITY(o.partner) AS id')
            ->innerJoin('o.lines', 'l')
            ->where('o.round = :round')
            ->andWhere('l.quantity > 0')
            ->setParameter('round', $round)
            ->getQuery()
            ->getSingleColumnResult();

        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * Apuntes de una socia listos para entregar y cuya entrega es futura (>= $from):
     * pedido colectivo CONFIRMADO y no cancelado, esté o no pagado: se entiende que
     * lo pagará de una manera o de otra, y el pago puede llegar después de la entrega.
     * Con ronda y líneas, ordenados por fecha de entrega. Para pintar en el calendario
     * (socio y gestor) lo que la socia va a recibir.
     *
     * @return ConsumerGroupOrder[]
     */
    public function findDeliverableUpcomingForPartner(Partner $partner, \DateTimeInterface $from): array
    {
        return $this->createQueryBuilder('o')
            ->addSelect('r', 'l', 'pr')
            ->innerJoin('o.round', 'r')
            ->leftJoin('r.producers', 'pr')
            ->leftJoin('o.lines', 'l')
            ->innerJoin('o.partner', 'p')
            ->where('o.partner = :partner')
            ->andWhere('r.confirmed = true')
            ->andWhere('r.status != :cancelled')
            ->andWhere('r.deliveryDate >= :from')
            ->setParameter('partner', $partner->getFamilyHead())
            ->setParameter('cancelled', \App\Entity\ConsumerGroupRound::STATUS_CANCELLED)
            ->setParameter('from', $from->format('Y-m-d'))
            ->orderBy('r.deliveryDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Pedidos que hay que entregar en un NODO dentro de un rango de fechas, para
     * que quien reparte sepa qué bultos saca además de las cestas.
     *
     * Mismo filtro de entregabilidad que {@see findDeliverableUpcomingForPartner()}
     * —confirmado y no cancelado, pagado o no—, y por el mismo motivo: la hoja tiene
     * que llevar exactamente lo que se le ha prometido a la socia en su
     * calendario. Dos reglas distintas serían un pedido que aparece en un sitio y
     * no en el otro.
     *
     * EL NODO SALE DEL GRUPO DE RECOGIDA HABITUAL de la socia. Un traslado
     * puntual de esa semana mueve la cesta pero no esto: el pedido lo lleva la
     * comisión al punto de siempre.
     *
     * @param Node               $node el punto de recogida
     * @param \DateTimeInterface $from principio del rango (incluido)
     * @param \DateTimeInterface $to   final del rango (incluido)
     *
     * @return ConsumerGroupOrder[] ordenados por socia
     */
    public function findDeliverableForNodeBetween(Node $node, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('o')
            ->addSelect('r', 'p')
            ->innerJoin('o.round', 'r')
            ->innerJoin('o.partner', 'p')
            ->innerJoin('p.weekly_basket_group', 'g')
            ->where('g.node = :node')
            ->andWhere('r.confirmed = true')
            ->andWhere('r.status != :cancelled')
            ->andWhere('r.deliveryDate BETWEEN :from AND :to')
            ->setParameter('node', $node)
            ->setParameter('cancelled', ConsumerGroupRound::STATUS_CANCELLED)
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.surname', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Lo que se puede cobrar por recibo de unas rondas (pedidos del grupo): los pedidos de
     * rondas confirmadas (no canceladas), sin pagar, que no van ya en otro recibo y de
     * socias a las que se puede pasar recibo. Con líneas, para sacar el importe sin una
     * consulta por pedido. Sólo de esas rondas: cada remesa cobra lo que se le elige.
     *
     * @param list<int> $roundIds
     *
     * @return ConsumerGroupOrder[] ordenados por socia y fecha de entrega
     */
    public function findToChargeByReceiptInRounds(array $roundIds): array
    {
        if ($roundIds === []) {
            return [];
        }

        return $this->chargeableByReceipt()
            ->addSelect('r', 'l', 'p')
            ->andWhere('r.id IN (:rounds)')->setParameter('rounds', $roundIds)
            ->orderBy('p.id', 'ASC')
            ->addOrderBy('r.deliveryDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Las rondas que tienen algo que cobrar por recibo, con cuántos pedidos: las que se pueden elegir al preparar una remesa. Las más recientes primero.
     *
     * @return list<array{round: ConsumerGroupRound, orders: int}>
     */
    public function findRoundsToChargeByReceipt(): array
    {
        $counts = [];
        foreach ($this->chargeableByReceipt()
            ->select('IDENTITY(o.round) AS roundId', 'COUNT(DISTINCT o.id) AS orders')
            ->groupBy('roundId')
            ->getQuery()
            ->getScalarResult() as $row) {
            $counts[(int) $row['roundId']] = (int) $row['orders'];
        }
        if ($counts === []) {
            return [];
        }

        $rounds = $this->getEntityManager()->getRepository(ConsumerGroupRound::class)
            ->findBy(['id' => array_keys($counts)], ['deliveryDate' => 'DESC', 'id' => 'DESC']);

        return array_map(static fn (ConsumerGroupRound $round): array => ['round' => $round, 'orders' => $counts[$round->getId()]], $rounds);
    }

    /**
     * La base de lo que se cobra por recibo: pedidos de rondas confirmadas y no canceladas,
     * sin pagar, fuera de otro recibo y de socias con recibo posible. Con alias `o`, `r`,
     * `l` y `p`.
     */
    private function chargeableByReceipt(): QueryBuilder
    {
        return $this->createQueryBuilder('o')
            ->innerJoin('o.round', 'r')
            ->innerJoin('o.partner', 'p')
            ->leftJoin('o.lines', 'l')
            ->where('r.confirmed = true')
            ->andWhere('r.status != :cancelled')
            ->andWhere('o.paidVia IS NULL')
            ->andWhere('o.remittanceLine IS NULL')
            ->andWhere(self::RECEIPT_CHARGEABLE)
            ->setParameter('cancelled', ConsumerGroupRound::STATUS_CANCELLED);
    }

    /**
     * Los pedidos que van en un recibo de una remesa del grupo de consumo ya
     * enviada: aquéllos cuyo pago lleva el banco
     * ({@see \App\Service\ConsumerGroup\ConsumerGroupReceiptSync}).
     *
     * @return list<ConsumerGroupOrder>
     */
    public function findInSentReceipts(): array
    {
        return $this->createQueryBuilder('o')
            ->innerJoin('o.remittanceLine', 'rl')->addSelect('rl')
            ->innerJoin('rl.remittance', 'rm')->addSelect('rm')
            ->where('rm.kind = :kind')
            ->andWhere('rm.status = :sent')
            ->setParameter('kind', Remittance::KIND_CONSUMER_GROUP)
            ->setParameter('sent', Remittance::STATUS_SENT)
            ->getQuery()
            ->getResult();
    }

    /**
     * Los pedidos que van en los recibos de una remesa, para comprobar antes de
     * enviarla que cada recibo sigue cuadrando con ellos.
     *
     * @param Remittance $remittance la remesa del grupo de consumo
     *
     * @return ConsumerGroupOrder[]
     */
    public function findInRemittance(Remittance $remittance): array
    {
        return $this->createQueryBuilder('o')
            ->innerJoin('o.remittanceLine', 'rl')
            ->where('rl.remittance = :remittance')
            ->setParameter('remittance', $remittance)
            ->getQuery()
            ->getResult();
    }

    /**
     * Todos los pedidos de la familia de una socia, con su ronda y líneas cargadas,
     * para pintar su panel (qué rondas ya tiene apuntadas y cuáles se le van a
     * entregar). Volumen pequeño (los pedidos de una familia), sin paginación.
     *
     * @return ConsumerGroupOrder[]
     */
    public function findByPartner(Partner $partner): array
    {
        return $this->createQueryBuilder('o')
            ->addSelect('r', 'l', 'pr')
            ->innerJoin('o.round', 'r')
            ->leftJoin('r.producers', 'pr')
            ->leftJoin('o.lines', 'l')
            ->where('o.partner = :partner')
            ->setParameter('partner', $partner->getFamilyHead())
            ->orderBy('r.deliveryDate', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Nº de pedidos por ronda, en una sola consulta. Para el listado de gestión sin
     * N+1. Cuenta filas de pedido (un pedido por socia), no distingue los vacíos:
     * el recuento fino de participantes se hace en la ficha con el agregador.
     *
     * @return array<int, int> round.id => nº de pedidos
     */
    public function countByRound(): array
    {
        $rows = $this->createQueryBuilder('o')
            ->select('IDENTITY(o.round) AS round_id', 'COUNT(o.id) AS total')
            ->groupBy('o.round')
            ->getQuery()
            ->getArrayResult();

        $byRound = [];
        foreach ($rows as $row) {
            $byRound[(int) $row['round_id']] = (int) $row['total'];
        }

        return $byRound;
    }

    /**
     * Pedidos NO vacíos de una ronda, con sus líneas y la socia, para la vista de
     * gestión (agregado y export al productor). Volumen pequeño (una ronda).
     *
     * @return ConsumerGroupOrder[]
     */
    public function findWithLinesForRound(ConsumerGroupRound $round): array
    {
        return $this->createQueryBuilder('o')
            ->addSelect('l', 'p')
            ->leftJoin('o.lines', 'l')
            ->leftJoin('o.partner', 'p')
            ->where('o.round = :round')
            ->setParameter('round', $round)
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.surname', 'ASC')
            ->addOrderBy('o.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Los pedidos que se pueden pagar por transferencia: sin pagar, de una ronda
     * confirmada y no cancelada, y que no van en un recibo ya enviado al banco (ése lo
     * cobra el banco o lo cierra su devolución). Con lo necesario para el total, el
     * nombre de toda la familia y la ronda, en una consulta: el cruce compara cada
     * movimiento contra todos.
     *
     * @return list<ConsumerGroupOrder>
     */
    public function findPayableByTransfer(): array
    {
        return $this->createQueryBuilder('o')
            ->addSelect('r', 'p', 'rel', 'l', 'ri')
            ->innerJoin('o.round', 'r')
            ->innerJoin('o.partner', 'p')
            ->leftJoin('p.relatives', 'rel')
            ->leftJoin('o.lines', 'l')
            ->leftJoin('l.roundItem', 'ri')
            ->leftJoin('o.remittanceLine', 'rl')
            ->leftJoin('rl.remittance', 'rm')
            ->where('o.paidVia IS NULL')
            ->andWhere('o.receiptReturned = false')
            ->andWhere('r.confirmed = true')
            ->andWhere('r.status != :cancelled')
            ->andWhere('rm.id IS NULL OR rm.status != :sent')
            ->setParameter('cancelled', ConsumerGroupRound::STATUS_CANCELLED)
            ->setParameter('sent', Remittance::STATUS_SENT)
            ->orderBy('r.deliveryDate', 'ASC')
            ->addOrderBy('o.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * El día del primer pedido que se hizo en la app: antes, ningún ingreso del banco
     * puede ser el pago de uno. Null si aún no hay ninguno.
     */
    public function firstCreatedOn(): ?\DateTimeImmutable
    {
        $first = $this->createQueryBuilder('o')->select('MIN(o.created)')->getQuery()->getSingleScalarResult();

        return $first === null ? null : (new \DateTimeImmutable((string) $first))->setTime(0, 0);
    }
}
