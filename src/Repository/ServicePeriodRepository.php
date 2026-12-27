<?php

namespace App\Repository;

use App\Entity\ServicePeriod;
use App\Entity\Tenant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ServicePeriod>
 */
class ServicePeriodRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ServicePeriod::class);
    }

    /**
     * @return ServicePeriod[] newest first
     */
    public function findAllByTenantOrdered(Tenant $tenant): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('p.year', 'DESC')
            ->addOrderBy('p.month', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findLatest(Tenant $tenant): ?ServicePeriod
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('p.year', 'DESC')
            ->addOrderBy('p.month', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findByYearMonth(Tenant $tenant, int $year, int $month): ?ServicePeriod
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.tenant = :tenant')
            ->andWhere('p.year = :year')
            ->andWhere('p.month = :month')
            ->setParameter('tenant', $tenant)
            ->setParameter('year', $year)
            ->setParameter('month', $month)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
