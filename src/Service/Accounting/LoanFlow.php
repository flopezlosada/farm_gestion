<?php

namespace App\Service\Accounting;

/**
 * Los dos sentidos del dinero de un préstamo. Los dos caen en los mismos grupos de
 * financiación, así que lo que los distingue es el signo del importe.
 */
enum LoanFlow: string
{
    case Received = 'in';
    case Repaid = 'out';

    /** Cómo se llama en las tablas. */
    public function label(): string
    {
        return match ($this) {
            self::Received => 'Préstamos recibidos',
            self::Repaid => 'Cuotas de préstamo',
        };
    }

    /** Si un importe con signo va en este sentido. */
    public function matches(float $amount): bool
    {
        return $this === self::Received ? $amount > 0 : $amount < 0;
    }
}
