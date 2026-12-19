<?php

namespace App\Service\Staff;

use App\Entity\User;
use App\Entity\Worker;
use App\Entity\WorkMonthClose;
use App\Repository\WorkerRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * El cierre mensual del registro de jornada: qué trabajadores tienen que
 * aprobarse cada mes, en qué estado está cada uno, y las dos operaciones
 * (aprobar y reabrir). La pantalla de cierre y el aviso a responsables leen de
 * aquí, para que "pendiente" signifique lo mismo en los dos sitios.
 *
 * Aprobar es responsabilidad de la ASOCIACIÓN, no del trabajador: no hay paso de
 * "conforme" del trabajador. El trabajador sigue viendo su registro.
 */
class WorkMonthClosing
{
    public function __construct(
        private readonly WorkerRepository $workers,
        private readonly MonthlyTimesheetReport $report,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Una fila por trabajador que tiene ese mes en su registro: dado de alta antes
     * de que acabara, y activo o con algo fichado ese mes (quien se fue a mitad de
     * mes también hay que cerrarlo).
     *
     * @param WorkMonth          $month Mes.
     * @param \DateTimeImmutable $today Hoy (Madrid), para no contar como hueco lo que aún no ha llegado.
     * @return list<array{worker: Worker, sheet: array, close: WorkMonthClose|null, issues: int}>
     *         `issues` = días que impiden aprobar: jornada sin cerrar o
     *         descuadrada, o día que le tocaba sin fichar ni ausencia.
     */
    public function rowsFor(WorkMonth $month, \DateTimeImmutable $today): array
    {
        $tz = new \DateTimeZone('Europe/Madrid');
        $rows = [];

        foreach ($this->workers->findBy([], ['name' => 'ASC']) as $worker) {
            if (!$this->hasRecordIn($worker, $month)) {
                continue;
            }

            $sheet = $this->report->forMonth($worker, $month->year, $month->month, $tz, $today);
            if (!$worker->isActive() && $sheet['workedDays'] === 0) {
                continue;
            }

            $rows[] = [
                'worker' => $worker,
                'sheet' => $sheet,
                'close' => $sheet['close'],
                'issues' => $sheet['issueDays'] + ($worker->isActive() ? $sheet['missingDays'] : 0),
            ];
        }

        return $rows;
    }

    /**
     * Las filas de {@see self::rowsFor()} que siguen sin aprobar.
     *
     * @param WorkMonth          $month Mes.
     * @param \DateTimeImmutable $today Hoy (Madrid).
     * @return list<array{worker: Worker, sheet: array, close: null, issues: int}>
     */
    public function pendingFor(WorkMonth $month, \DateTimeImmutable $today): array
    {
        return array_values(array_filter($this->rowsFor($month, $today), static fn (array $row) => $row['close'] === null));
    }

    /**
     * Todos los meses cerrados con algo sin aprobar, del más reciente al más
     * antiguo, desde el primer mes con registro. Sólo cuenta los terminados: el
     * en curso aún no se puede aprobar.
     *
     * @param \DateTimeImmutable $today Hoy (Madrid).
     * @param int                $limit Meses máximos hacia atrás, para no recorrer años de historia.
     * @return list<array{month: WorkMonth, rows: list<array{worker: Worker, sheet: array, close: null, issues: int}>}>
     */
    public function pendingSince(\DateTimeImmutable $today, int $limit = 24): array
    {
        $floors = array_filter(array_map(
            static fn (Worker $w): ?\DateTimeImmutable => $w->getRecordFloor(),
            $this->workers->findBy([]),
        ));
        if ($floors === []) {
            return [];
        }

        $first = WorkMonth::containing(min($floors));
        $month = WorkMonth::containing($today)->previous();
        $found = [];

        for ($i = 0; $i < $limit && $month->start() >= $first->start(); ++$i) {
            $rows = $this->pendingFor($month, $today);
            if ($rows !== []) {
                $found[] = ['month' => $month, 'rows' => $rows];
            }
            $month = $month->previous();
        }

        return $found;
    }

    /**
     * Aprueba el mes de un trabajador. Desde ese momento el mes queda bloqueado
     * ({@see ClosedWorkMonths}).
     *
     * Sólo se aprueba un mes TERMINADO en el que cada día que le tocaba está
     * explicado: una entrada sin salida no suma horas, así que aprobarla dejaría
     * un resumen que dice menos de lo que se trabajó; y un día sin fichar ni
     * ausencia es una pregunta sin contestar (¿trabajó y no fichó, o no vino?).
     * Lo que no se trabajó se justifica con una ausencia (permiso, huelga…),
     * nunca rellenando el horario: el registro es de la jornada REAL.
     *
     * @param Worker             $worker Trabajador.
     * @param WorkMonth          $month  Mes.
     * @param User|null          $by     Quién aprueba.
     * @param \DateTimeImmutable $now    Ahora.
     * @return WorkMonthClose
     *
     * @throws \DomainException Si el mes no se puede aprobar; el mensaje se enseña tal cual.
     */
    public function approve(Worker $worker, WorkMonth $month, ?User $by, \DateTimeImmutable $now): WorkMonthClose
    {
        if (!$month->hasEndedAt($now)) {
            throw new \DomainException(sprintf('%s aún no ha terminado: se aprueba a partir del día 1 del mes siguiente.', ucfirst($month->label())));
        }

        if (!$this->hasRecordIn($worker, $month)) {
            throw new \DomainException(sprintf('%s aún no tenía registro de jornada en %s.', $worker->getName(), $month->label()));
        }

        $sheet = $this->report->forMonth($worker, $month->year, $month->month, new \DateTimeZone('Europe/Madrid'), $now);
        if ($sheet['close'] !== null) {
            throw new \DomainException(sprintf('%s de %s ya estaba aprobado.', ucfirst($month->label()), $worker->getName()));
        }

        $issues = $sheet['issueDays'];
        if ($issues > 0) {
            throw new \DomainException(sprintf(
                '%s tiene %d día%s con una jornada sin cerrar o descuadrada. Corrígelo antes de aprobar el mes.',
                $worker->getName(),
                $issues,
                $issues === 1 ? '' : 's',
            ));
        }

        // Quien ya no trabaja aquí no tiene fecha de baja en su ficha: los días
        // después de irse saldrían como huecos y no habría forma honesta de
        // justificarlos. Para esa persona sólo bloquean las jornadas a medias.
        $missing = $worker->isActive() ? $sheet['missingDays'] : 0;
        if ($missing > 0) {
            throw new \DomainException(sprintf(
                '%s tiene %d día%s sin fichar y sin ausencia. Corrige los fichajes o registra la ausencia (permiso, huelga…) antes de aprobar el mes.',
                $worker->getName(),
                $missing,
                $missing === 1 ? '' : 's',
            ));
        }

        $close = new WorkMonthClose($worker, $month, $by, $now);
        $this->em->persist($close);
        $this->em->flush();

        return $close;
    }

    /**
     * Reabre un mes aprobado para poder corregirlo. Queda la traza de quién y
     * cuándo, y habrá que volver a aprobarlo.
     *
     * @param WorkMonthClose     $close Aprobación vigente.
     * @param User|null          $by    Quién reabre.
     * @param \DateTimeImmutable $now   Ahora.
     * @return void
     *
     * @throws \LogicException Si ya estaba reabierta.
     */
    public function reopen(WorkMonthClose $close, ?User $by, \DateTimeImmutable $now): void
    {
        $close->reopen($by, $now);
        $this->em->flush();
    }

    /**
     * ¿Tiene ese mes algún día con registro exigible? No, si el suelo del
     * registro (alta o inicio del registro en la app) cae después del mes, o si
     * la ficha no tiene alta.
     *
     * @param Worker    $worker Trabajador.
     * @param WorkMonth $month  Mes.
     * @return bool
     */
    private function hasRecordIn(Worker $worker, WorkMonth $month): bool
    {
        $floor = $worker->getRecordFloor();

        return $floor !== null && $floor->format('Y-m-d') < $month->end()->format('Y-m-d');
    }
}
