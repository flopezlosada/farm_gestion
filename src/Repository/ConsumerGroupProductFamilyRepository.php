<?php

namespace App\Repository;

use App\Entity\ConsumerGroupProductFamily;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ConsumerGroupProductFamily>
 */
class ConsumerGroupProductFamilyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConsumerGroupProductFamily::class);
    }
}
