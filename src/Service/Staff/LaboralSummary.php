<?php

namespace App\Service\Staff;

use App\Repository\AbsenceRepository;

/**
 * Lo que espera a quien lleva el personal: vacaciones por decidir, bajas y
 * permisos que los trabajadores han registrado esta semana (no pasan por
 * aprobación, así que no salen en ninguna cola) y el mes anterior sin aprobar.
 *
 * Lo comparten la portada de gestión y el panel de Personal.
 */
class LaboralSummary
{
    /**
     * @param AbsenceRepository $absences Ausencias.
     * @param WorkMonthClosing  $closing  Aprobación mensual del registro.
     */
    public function __construct(
        private readonly AbsenceRepository $absences,
        private readonly WorkMonthClosing $closing,
    ) {
    }

    /**
     * Sólo el mes anterior: el en curso aún no se puede cerrar, y uno más viejo
     * sin aprobar ya lo persigue el recordatorio de los días 1, 5 y 10.
     *
     * @return array{
     *     requests: \App\Entity\Absence[],
     *     self_registered: \App\Entity\Absence[],
     *     month: WorkMonth,
     *     pending_months: list<array{worker: \App\Entity\Worker, sheet: array, close: null, issues: int}>
     * }
     */
    public function build(): array
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Madrid'));
        $month = WorkMonth::containing($today)->previous();

        return [
            'requests' => $this->absences->findPendingRequests(),
            'self_registered' => $this->absences->findSelfRegisteredSince($today->modify('-7 days')),
            'month' => $month,
            'pending_months' => $this->closing->pendingFor($month, $today),
        ];
    }
}
