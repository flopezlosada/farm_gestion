<?php

namespace App\Service\Accounting\Remittance;

use App\Entity\ConsumerGroupOrder;
use App\Entity\Remittance;
use App\Entity\RemittanceLine;
use App\Entity\User;
use App\Service\Accounting\MonthNames;

/**
 * El borrador de una remesa del grupo de consumo: un recibo por socia con la suma de los
 * pedidos que se le pasan. Cada pedido queda enlazado a su recibo, que es lo que al enviar
 * la remesa dice cuáles están cobrados.
 *
 * Qué pedidos entran lo decide quien llama
 * ({@see \App\Repository\ConsumerGroupOrderRepository::findToChargeByReceiptInRounds()}):
 * aquí sólo se agrupan, para poder probarlo sin base de datos.
 */
class RemittanceFromConsumerGroup
{
    /**
     * El borrador con esos pedidos, agrupados por socia.
     *
     * @param \DateTimeInterface       $month    cualquier día del mes que se cobra
     * @param list<ConsumerGroupOrder> $orders   los pedidos que se cobran en esta remesa
     * @param User|null                $by       quien la prepara
     * @param string|null              $label    cómo se llama; por defecto, «Grupo de consumo» y el mes
     * @param int                      $sequence qué número de orden tiene entre las del mes (desde 1); la referencia de cada recibo lo lleva siempre, para no repetir la de las remesas anteriores, que no tenían número
     */
    public function build(\DateTimeInterface $month, array $orders, ?User $by, ?string $label = null, int $sequence = 1): Remittance
    {
        $period = Remittance::firstOfMonth($month);
        $label = $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 120) : sprintf('Grupo de consumo %s %s', mb_strtoupper(MonthNames::long((int) $period->format('n'))), $period->format('Y'));
        $remittance = new Remittance(Remittance::KIND_CONSUMER_GROUP, $period, $label, Remittance::SOURCE_APP, $by, $sequence);
        $stamp = sprintf('%s-%d', $period->format('Ym'), $sequence);

        foreach ($this->byPartner($orders) as $partnerOrders) {
            $cents = array_sum(array_map(static fn (ConsumerGroupOrder $o): int => (int) round($o->getTotal() * 100), $partnerOrders));
            if ($cents <= 0) {
                continue;
            }
            $payer = $partnerOrders[0]->getPartner();
            $line = RemittanceLine::forPayer($payer, number_format($cents / 100, 2, '.', ''), sprintf('GC %s %s', $stamp, $payer->getMandateReference()));
            $remittance->addLine($line);
            foreach ($partnerOrders as $order) {
                $order->setRemittanceLine($line);
            }
        }

        return $remittance;
    }

    /**
     * Los pedidos agrupados por socia, en el orden en que llegan.
     *
     * @param list<ConsumerGroupOrder> $orders
     *
     * @return array<int, non-empty-list<ConsumerGroupOrder>>
     */
    private function byPartner(array $orders): array
    {
        $groups = [];
        foreach ($orders as $order) {
            $groups[spl_object_id($order->getPartner())][] = $order;
        }

        return $groups;
    }
}
