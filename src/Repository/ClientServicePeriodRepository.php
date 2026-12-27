<?php

namespace App\Repository;

use App\Entity\ClientServicePeriod;
use App\Entity\ServicePeriod;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ClientServicePeriod>
 */
class ClientServicePeriodRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ClientServicePeriod::class);
    }

    /**
     * @return ClientServicePeriod[]
     */
    public function findAllByPeriod(ServicePeriod $period): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.period = :period')
            ->setParameter('period', $period)
            ->getQuery()
            ->getResult();
    }

    public function findByClientAndPeriod(int $clientId, ServicePeriod $period): ?ClientServicePeriod
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.client = :client')
            ->andWhere('r.period = :period')
            ->setParameter('client', $clientId)
            ->setParameter('period', $period)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
