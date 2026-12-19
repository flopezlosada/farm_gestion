<?php

namespace App\Service\Staff;

/**
 * Saldo de vacaciones de un trabajador en un año natural, en días laborables.
 *
 * Los días arrastrados del año anterior se gastan primero y caducan el 31 de
 * marzo: lo que a esa fecha no se ha disfrutado se pierde. El tipo no deja
 * construir un saldo incoherente: el arrastre «vigente» sale de {@see self::$carryExpired},
 * no se pasa suelto.
 */
final readonly class VacationBalance
{
    /**
     * @param int  $year                Año natural.
     * @param int  $base                Días del convenio de ese año.
     * @param int  $extra               Días apuntados (libre disposición, correcciones).
     * @param int  $carryIn             Días que llegan del año anterior.
     * @param int  $used                Días laborables de vacaciones aprobadas en el año.
     * @param int  $usedUntilDeadline   De ellos, los disfrutados hasta el 31 de marzo.
     * @param bool $carryExpired        Si ya pasó el 31 de marzo de ese año.
     */
    public function __construct(
        public int $year,
        public int $base,
        public int $extra,
        public int $carryIn,
        public int $used,
        public int $usedUntilDeadline,
        public bool $carryExpired,
    ) {
    }

    /**
     * Días arrastrados que se han gastado hasta el 31 de marzo.
     *
     * @return int
     */
    public function carryUsed(): int
    {
        return min($this->carryIn, $this->usedUntilDeadline);
    }

    /**
     * Días arrastrados que aún se pueden gastar antes de que caduquen. Cero una
     * vez pasado el 31 de marzo.
     *
     * @return int
     */
    public function carryPending(): int
    {
        return $this->carryExpired ? 0 : $this->carryIn - $this->carryUsed();
    }

    /**
     * Días arrastrados que se han perdido por no gastarse a tiempo.
     *
     * @return int
     */
    public function carryLost(): int
    {
        return $this->carryExpired ? $this->carryIn - $this->carryUsed() : 0;
    }

    /**
     * Días de que dispone en el año: convenio, extra y arrastre vigente.
     *
     * @return int
     */
    public function total(): int
    {
        return $this->base + $this->extra + ($this->carryExpired ? $this->carryUsed() : $this->carryIn);
    }

    /**
     * Días que le quedan (negativo si ha aprobado de más).
     *
     * @return int
     */
    public function remaining(): int
    {
        return $this->total() - $this->used;
    }
}
