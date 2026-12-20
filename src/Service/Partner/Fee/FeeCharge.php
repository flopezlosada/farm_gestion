<?php

namespace App\Service\Partner\Fee;

use App\Entity\FeeConcept;
use App\Entity\IssuedInvoice;
use App\Entity\Partner;

/**
 * Una cuota de socix que toca a un hogar este mes: la de inscripción el mes de su
 * primera cesta, o la de mantenimiento cuando se le sume a mano. Va en el recibo de quien
 * paga la cesta de ese hogar.
 *
 * Sin precio ese día no hay importe (null, no cero): la cuota no se puede dar por
 * buena, igual que una cesta sin tarifa.
 */
final class FeeCharge
{
    public function __construct(
        public readonly FeeConcept $concept,
        public readonly Partner $household,
        public readonly ?int $cents,
    ) {
    }

    /** Si falta su precio. */
    public function isMissing(): bool
    {
        return $this->cents === null;
    }

    /** El importe en euros, «25.00»; null si falta el precio. */
    public function getTotal(): ?string
    {
        return $this->cents === null ? null : IssuedInvoice::fromCents($this->cents);
    }
}
