<?php

namespace App\Repository;

use App\Entity\Worker;
use App\Entity\WorkerVacationAdjustment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<WorkerVacationAdjustment>
 */
class WorkerVacationAdjustmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WorkerVacationAdjustment::class);
    }

    /**
     * Apuntes de un trabajador en un año, del más antiguo al más reciente.
     *
     * @param Worker $worker Trabajador.
     * @param int    $year   Año natural.
     *
     * @return list<WorkerVacationAdjustment>
     */
    public function findForWorkerInYear(Worker $worker, int $year): array
    {
        return $this->findBy(['worker' => $worker, 'year' => $year], ['created' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * Suma de los días apuntados a un trabajador en un año.
     *
     * @param Worker $worker Trabajador.
     * @param int    $year   Año natural.
     *
     * @return int Días (puede ser 0 o negativo).
     */
    public function sumForWorkerInYear(Worker $worker, int $year): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COALESCE(SUM(a.days), 0)')
            ->andWhere('a.worker = :worker')
            ->andWhere('a.year = :year')
            ->setParameter('worker', $worker)
            ->setParameter('year', $year)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
