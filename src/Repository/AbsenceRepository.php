<?php

namespace App\Repository;

use App\Entity\Absence;
use App\Entity\Worker;
use App\Service\Accounting\PayrollCost;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method Absence|null find($id, $lockMode = null, $lockVersion = null)
 * @method Absence|null findOneBy(array $criteria, array $orderBy = null)
 * @method Absence[]    findAll()
 * @method Absence[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class AbsenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Absence::class);
    }

    /**
     * Vacaciones APROBADAS de un trabajador que solapan un año natural. Es la
     * base para calcular el saldo de vacaciones del año (días/año − días
     * aprobados). Trae las que empiezan dentro del año o lo cruzan, para que el
     * servicio recorte al tramo del año al contar días laborables.
     *
     * @param Worker $worker Trabajador.
     * @param int    $year   Año natural.
     * @return Absence[]
     */
    public function findApprovedVacationsForWorkerInYear(Worker $worker, int $year): array
    {
        $yearStart = new \DateTimeImmutable(sprintf('%d-01-01', $year));
        $yearEnd = new \DateTimeImmutable(sprintf('%d-12-31', $year));

        return $this->createQueryBuilder('a')
            ->andWhere('a.worker = :worker')
            ->andWhere('a.type = :type')
            ->andWhere('a.status = :status')
            ->andWhere('a.startDate <= :yearEnd')
            ->andWhere('a.endDate >= :yearStart')
            ->setParameter('worker', $worker)
            ->setParameter('type', Absence::TYPE_VACATION)
            ->setParameter('status', Absence::STATUS_APPROVED)
            ->setParameter('yearStart', $yearStart)
            ->setParameter('yearEnd', $yearEnd)
            ->orderBy('a.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Las bajas médicas APROBADAS de todo el mundo que tocan un año natural, en una
     * sola consulta: lo que necesita la previsión de sueldos
     * ({@see PayrollCost}). Trae también las que empezaron
     * antes, porque los días de baja se numeran desde su inicio. Una baja abierta
     * toca todo lo posterior a su inicio.
     *
     * @param int $year Año natural.
     * @return list<Absence>
     */
    public function findApprovedSickLeavesTouchingYear(int $year): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.type = :type')
            ->andWhere('a.status = :status')
            ->andWhere('a.startDate <= :to')
            ->andWhere('a.endDate IS NULL OR a.endDate >= :from')
            ->setParameter('type', Absence::TYPE_SICK_LEAVE)
            ->setParameter('status', Absence::STATUS_APPROVED)
            ->setParameter('from', new \DateTimeImmutable($year . '-01-01'))
            ->setParameter('to', new \DateTimeImmutable($year . '-12-31'))
            ->orderBy('a.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Ausencias APROBADAS de un trabajador (de cualquier tipo: vacaciones, baja,
     * permiso…) que solapan el rango [from, to]. Sirve para excluir del panel de
     * huecos los días cubiertos por una ausencia justificada (un día de baja no
     * es un fichaje olvidado). Una baja abierta solapa con todo lo posterior a
     * su inicio.
     *
     * @param Worker             $worker Trabajador.
     * @param \DateTimeImmutable $from   Inicio del rango (incluido).
     * @param \DateTimeImmutable $to     Fin del rango (incluido).
     * @return Absence[]
     */
    public function findApprovedForWorkerBetween(Worker $worker, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.worker = :worker')
            ->andWhere('a.status = :status')
            ->andWhere('a.startDate <= :to')
            ->andWhere('a.endDate IS NULL OR a.endDate >= :from')
            ->setParameter('worker', $worker)
            ->setParameter('status', Absence::STATUS_APPROVED)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('a.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Los días que cubren las ausencias APROBADAS de un trabajador que solapan
     * [from, to], con el tipo de ausencia de cada uno. Es lo que necesitan el
     * calendario, el resumen del mes y el panel de huecos: no la ausencia, sino
     * qué días deja explicados. Una baja abierta cubre hasta `to`.
     *
     * @param Worker             $worker Trabajador.
     * @param \DateTimeImmutable $from   Inicio del rango (incluido).
     * @param \DateTimeImmutable $to     Fin del rango (incluido).
     * @return array<string, string> Tipo de ausencia por día 'Y-m-d'.
     */
    public function coveredDaysForWorkerBetween(Worker $worker, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $covered = [];
        foreach ($this->findApprovedForWorkerBetween($worker, $from, $to) as $absence) {
            $cursor = $absence->getStartDate();
            $end = $absence->getEndDateOr($to);
            while ($cursor <= $end) {
                $covered[$cursor->format('Y-m-d')] = $absence->getType();
                $cursor = $cursor->modify('+1 day');
            }
        }

        return $covered;
    }

    /**
     * Ausencias VIGENTES (solicitadas o aprobadas) de un trabajador que solapan el
     * rango [from, to]. Sirve para impedir solicitar/registrar dos ausencias en las
     * mismas fechas. Las rechazadas y canceladas no cuentan (no ocupan). Una
     * baja abierta ocupa todo lo posterior a su inicio: hasta que tenga el alta
     * no cabe otra ausencia detrás.
     *
     * @param \DateTimeImmutable|null $to      Fin del rango (incluido), o null si el rango es una baja abierta.
     * @param Absence|null            $exclude Ausencia a excluir (al editar una existente), o null.
     * @return Absence[]
     */
    public function findOverlappingForWorker(Worker $worker, \DateTimeImmutable $from, ?\DateTimeImmutable $to, ?Absence $exclude = null): array
    {
        $qb = $this->createQueryBuilder('a')
            ->andWhere('a.worker = :worker')
            ->andWhere('a.status IN (:active)')
            ->andWhere('a.endDate IS NULL OR a.endDate >= :from')
            ->setParameter('worker', $worker)
            ->setParameter('active', [Absence::STATUS_REQUESTED, Absence::STATUS_APPROVED])
            ->setParameter('from', $from);

        if ($to !== null) {
            $qb->andWhere('a.startDate <= :to')->setParameter('to', $to);
        }

        if ($exclude !== null && $exclude->getId() !== null) {
            $qb->andWhere('a.id != :exclude')->setParameter('exclude', $exclude->getId());
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Año de la ausencia más antigua (por fecha de inicio), opcionalmente de un
     * trabajador concreto. Sirve para no ofrecer navegar a años pasados sin datos.
     *
     * @param Worker|null $worker Trabajador, o null para todo el equipo.
     * @return int|null Año, o null si no hay ausencias.
     */
    public function earliestStartYear(?Worker $worker = null): ?int
    {
        $qb = $this->createQueryBuilder('a')->select('MIN(a.startDate)');
        if ($worker !== null) {
            $qb->andWhere('a.worker = :worker')->setParameter('worker', $worker);
        }

        $min = $qb->getQuery()->getSingleScalarResult();

        return $min !== null ? (int) (new \DateTimeImmutable((string) $min))->format('Y') : null;
    }

    /**
     * Ausencias pendientes de decisión (solicitadas), ordenadas por fecha de
     * inicio. Es la bandeja de aprobación del supervisor.
     *
     * @return Absence[]
     */
    public function findPendingRequests(): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.status = :status')
            ->setParameter('status', Absence::STATUS_REQUESTED)
            ->orderBy('a.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Bajas y permisos que el propio trabajador ha registrado desde una fecha.
     *
     * No pasan por aprobación (constan al guardarlos), así que quien lleva el
     * personal no las ve en ninguna cola: sólo se entera si abre la ficha. Se
     * distinguen de las que registra el supervisor porque éste siempre queda
     * como `approvedBy`; las del trabajador no tienen a nadie.
     *
     * @param \DateTimeImmutable $since Desde cuándo (fecha de registro, no de la ausencia).
     *
     * @return Absence[] De la más reciente a la más antigua.
     */
    public function findSelfRegisteredSince(\DateTimeImmutable $since): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.status = :status')
            ->andWhere('a.approvedBy IS NULL')
            ->andWhere('a.created >= :since')
            ->setParameter('status', Absence::STATUS_APPROVED)
            ->setParameter('since', $since)
            ->orderBy('a.created', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Bajas médicas aprobadas que siguen sin fecha de alta.
     *
     * @return Absence[] De la más antigua a la más reciente.
     */
    public function findOpenSickLeaves(): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.type = :type')
            ->andWhere('a.status = :status')
            ->andWhere('a.endDate IS NULL')
            ->setParameter('type', Absence::TYPE_SICK_LEAVE)
            ->setParameter('status', Absence::STATUS_APPROVED)
            ->orderBy('a.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
