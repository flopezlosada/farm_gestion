<?php

namespace App\Service\Accounting\Remittance;

use App\Entity\Partner;
use App\Entity\Remittance;
use App\Entity\RemittanceLine;
use App\Entity\User;

/**
 * El borrador de una remesa del mismo importe para todas las personas de una base: una
 * derrama, una cuota de socix. Se cobra por hogar, a quien lo encabeza, y sólo entra si
 * paga por recibo y tiene mandato completo; el resto se cuenta para avisar, porque no
 * se le puede domiciliar.
 */
class FlatRemittance
{
    /**
     * Lo que se añade a la referencia del adeudo para que no coincida con la del recibo
     * de cesta del mismo mes y mandato.
     */
    private const REFERENCE_SUFFIX = [
        Remittance::KIND_MEMBERSHIP => 'CS',
        Remittance::KIND_OTHER => 'EX',
    ];

    /**
     * Los hogares de una base: quien encabeza la familia de cada persona, una vez cada
     * uno. Es a quien se le pasa el recibo, igual que en las cuotas de cesta.
     *
     * @param list<Partner> $payers La base ya resuelta; puede traer a varias personas del mismo hogar. Si quien lo encabeza está de baja, el hogar no sale: no hay a quién pasarle el recibo.
     *
     * @return list<Partner>
     */
    public function households(array $payers): array
    {
        $heads = array_filter(
            array_map(static fn (Partner $p): Partner => $p->getFamilyHead(), $payers),
            static fn (Partner $head): bool => $head->getStatus() !== Partner::STATUS_BAJA,
        );

        return array_values(array_combine(array_map(spl_object_id(...), $heads), $heads));
    }

    /**
     * El borrador, con un recibo de `$amount` por cada hogar al que se puede pasar recibo.
     *
     * @param string        $kind   Remittance::KIND_MEMBERSHIP o KIND_OTHER.
     * @param list<Partner> $payers La base ya resuelta; varias personas del mismo hogar dan un solo recibo.
     *
     * @throws \InvalidArgumentException Si el tipo es el de cuotas de cesta, que sale del cálculo.
     */
    public function build(string $kind, \DateTimeImmutable $period, string $label, string $amount, array $payers, ?User $by): Remittance
    {
        $suffix = self::REFERENCE_SUFFIX[$kind] ?? throw new \InvalidArgumentException(sprintf('Una remesa de «%s» no es de importe fijo.', $kind));
        $remittance = new Remittance($kind, $period, $label, Remittance::SOURCE_APP, $by);
        $reference = static fn (Partner $p): string => sprintf('%s %s%s', $p->getMandateReference(), $period->format('Ym'), $suffix);

        foreach (array_filter($this->households($payers), static fn (Partner $p): bool => $p->canBeChargedByReceipt()) as $payer) {
            $remittance->addLine(RemittanceLine::forPayer($payer, $amount, $reference($payer)));
        }

        return $remittance;
    }
}
