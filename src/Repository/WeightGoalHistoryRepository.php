<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use App\Entity\Milestone;
use App\Entity\WeightGoalHistory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<WeightGoalHistory> */
final class WeightGoalHistoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WeightGoalHistory::class);
    }

    /** @return list<WeightGoalHistory> */
    public function forOwner(User $owner, bool $forUpdate = true): array
    {
        $query = $this->createQueryBuilder('goal')->where('goal.owner = :owner')->setParameter('owner', $owner)->getQuery();
        if ($forUpdate) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return $query->getResult();
    }

    public function currentFinalGoal(User $owner): ?WeightGoalHistory
    {
        return $this->createQueryBuilder('goal')
            ->where('goal.owner = :owner AND goal.intermediate = false AND goal.current = true')->setParameter('owner', $owner)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult();
    }

    public function forMilestone(Milestone $milestone): ?WeightGoalHistory
    {
        return $this->createQueryBuilder('goal')->where('goal.milestone = :milestone')->setParameter('milestone', $milestone)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult();
    }

    /** @return list<WeightGoalHistory> */
    public function achievedForOwner(User $owner): array
    {
        return $this->createQueryBuilder('goal')
            ->where('goal.owner = :owner AND goal.achievedAt IS NOT NULL')
            ->setParameter('owner', $owner)->orderBy('goal.achievedAt', 'DESC')->addOrderBy('goal.id', 'DESC')
            ->getQuery()->getResult();
    }
}
