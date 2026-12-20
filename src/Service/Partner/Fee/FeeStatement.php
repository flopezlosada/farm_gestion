<?php

namespace App\Service\Partner\Fee;

use App\Entity\FeeAdjustment;
use App\Entity\FeeConcept;
use App\Entity\IssuedInvoice;
use App\Entity\Partner;
use App\Entity\PartnerPaymentMethod;

/**
 * Lo que se le cobra a quien paga en un mes: las cestas de su familia (y las que paga
 * de otrxs), las cuotas de socix que toquen a esos hogares, más sus ajustes. Es lo que
 * será un recibo de la remesa.
 *
 * Dice también por qué no se le puede cobrar todavía: falta el precio de algo que
 * tiene, no tiene mandato de domiciliación, el total no sale positivo, o su cesta es
 * de alguien que dejó de trabajar en la asociación y nadie ha decidido si la paga.
 * Si todo lo suyo es cesta de trabajador, gratis, no hay recibo ni problema
 * ({@see self::isFree()}).
 */
final class FeeStatement
{
    /** @var list<FeeLine> */
    private array $lines = [];

    /** @var list<FeeAdjustment> */
    private array $adjustments = [];

    /** @var list<FeeCharge> */
    private array $charges = [];

    public function __construct(public readonly Partner $payer)
    {
    }

    public function addLine(FeeLine $line): void
    {
        $this->lines[] = $line;
    }

    public function addAdjustment(FeeAdjustment $adjustment): void
    {
        $this->adjustments[] = $adjustment;
    }

    /** Una cuota de socix de uno de los hogares cuyas cestas paga. */
    public function addCharge(FeeCharge $charge): void
    {
        $this->charges[] = $charge;
    }

    /** @return list<FeeCharge> */
    public function getCharges(): array
    {
        return $this->charges;
    }

    /** Lo que suman las cuotas de socix, en céntimos. */
    public function getChargesCents(): int
    {
        return array_sum(array_map(static fn (FeeCharge $c): int => $c->cents ?? 0, $this->charges));
    }

    /** @return list<FeeLine> */
    public function getLines(): array
    {
        return $this->lines;
    }

    /** @return list<FeeAdjustment> */
    public function getAdjustments(): array
    {
        return $this->adjustments;
    }

    public function getBasketsCents(): int
    {
        return array_sum(array_map(static fn (FeeLine $l): int => $l->getCents(), $this->lines));
    }

    public function getAdjustmentsCents(): int
    {
        return array_sum(array_map(static fn (FeeAdjustment $a): int => IssuedInvoice::toCents($a->getAmount()), $this->adjustments));
    }

    public function getCents(): int
    {
        return $this->getBasketsCents() + $this->getChargesCents() + $this->getAdjustmentsCents();
    }

    public function getTotal(): string
    {
        return IssuedInvoice::fromCents($this->getCents());
    }

    /**
     * Si el total necesita explicación: paga más de una cesta, alguna sólo parte del
     * mes o con varias partes (huevos, transporte), una cuota de socix o tiene ajustes.
     * Con una sola cesta entera de sólo verdura el total ES la tarifa.
     */
    public function needsBreakdown(): bool
    {
        return count($this->lines) > 1
            || $this->adjustments !== []
            || $this->charges !== []
            || array_filter($this->lines, static fn (FeeLine $l): bool => $l->isPartial() || $l->freeWeeks > 0 || $l->hasSeveralParts()) !== [];
    }

    /**
     * Si no se le cobra nada porque todas sus cestas son de trabajador, gratis, y no
     * tiene ajustes ni cuotas de socix que sumen. No es un recibo que falle: es que no
     * hay recibo. Un hogar con todas sus cestas así no paga inscripción ni mantenimiento
     * ({@see MonthlyFeeCalculator::compute()}); si las tiene es porque el hogar paga
     * otra cesta, y entonces sí hay recibo.
     */
    public function isFree(): bool
    {
        return $this->lines !== []
            && array_filter($this->lines, static fn (FeeLine $l): bool => !$l->isFree()) === []
            && $this->charges === []
            && $this->getAdjustmentsCents() <= 0;
    }

    /**
     * Si la ficha de quien paga dice que no paga (convenio, hace el reparto…): lo que
     * suma es lo que costaría, no algo que se le cobre, y no lleva cuotas de socix.
     */
    public function isNotCharged(): bool
    {
        return $this->payer->getPaymentMethod() === PartnerPaymentMethod::NotCharged;
    }

    /**
     * Los conceptos sin precio que tiene alguna de sus cestas o de sus cuotas de socix.
     *
     * @return list<FeeConcept>
     */
    public function getMissingConcepts(): array
    {
        $missing = [];
        foreach ($this->lines as $line) {
            foreach ($line->missing as $concept) {
                $missing[$concept->value] = $concept;
            }
        }
        foreach ($this->charges as $charge) {
            if ($charge->isMissing()) {
                $missing[$charge->concept->value] = $charge->concept;
            }
        }

        return array_values($missing);
    }

    /**
     * Por qué no se le puede pasar el recibo tal cual.
     *
     * @return list<string>
     */
    public function getProblems(): array
    {
        // Quien no paga no tiene nada que arreglar: ni precio ni mandato le cambian nada.
        if ($this->isFree() || $this->isNotCharged()) {
            return [];
        }
        $missing = $this->getMissingConcepts();
        $undecided = array_filter($this->lines, static fn (FeeLine $l): bool => $l->undecidedWeeks > 0) !== [];

        return array_values(array_filter([
            $undecided ? 'Dejó de trabajar en la asociación y nadie ha decidido si paga su cesta o se le regala: hay que decidirlo en su ficha de trabajador.' : null,
            $missing !== [] ? 'Falta el precio de ' . $this->describeMissing() . '.' : null,
            $this->payer->paysByReceipt() && !$this->payer->hasDirectDebit() ? 'No tiene mandato de domiciliación completo (cuenta, referencia y fecha).' : null,
            $missing === [] && $this->getCents() <= 0 ? 'Le sale ' . number_format($this->getCents() / 100, 2, ',', '.') . ' €: no hay nada que cobrarle.' : null,
        ]));
    }

    /**
     * Los conceptos sin precio en palabras, «quincenal, docena semanal», o null si no
     * falta ninguno.
     */
    public function describeMissing(): ?string
    {
        $missing = $this->getMissingConcepts();

        return $missing === [] ? null : implode(', ', array_map(static fn (FeeConcept $c): string => mb_strtolower($c->label()), $missing));
    }

    /** Si se le puede pasar el recibo: paga por recibo, tiene todo y algo que cobrar. */
    public function isChargeable(): bool
    {
        return !$this->isFree() && $this->payer->paysByReceipt() && $this->getProblems() === [];
    }

    /**
     * Las personas cuyas cestas paga, sin repetir y sin contarse a sí mismx.
     *
     * @return list<Partner>
     */
    public function getCoveredPartners(): array
    {
        $covered = [];
        foreach ($this->lines as $line) {
            $partner = $line->share->getPartner();
            if ($partner !== null && $partner !== $this->payer) {
                $covered[spl_object_id($partner)] = $partner;
            }
        }

        return array_values($covered);
    }
}
