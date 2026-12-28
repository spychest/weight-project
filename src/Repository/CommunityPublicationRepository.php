<?php

declare(strict_types=1);

namespace App\Repository;

use App\Community\CommunityPublicationType;
use App\Entity\CommunityPublication;
use App\Entity\User;
use App\Service\Community\CommunityAccessPolicy;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CommunityPublication> */
final class CommunityPublicationRepository extends ServiceEntityRepository
{
    public const BATCH_SIZE = 20;

    /** @param list<int> $ids
     *  @return list<CommunityPublication>
     */
    public function findByIdsWithAuthors(array $ids): array
    {
        return $this->createQueryBuilder('publication')->innerJoin('publication.author', 'author')->addSelect('author')
            ->where('publication.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult();
    }

    public function __construct(ManagerRegistry $registry, private readonly CommunityAccessPolicy $accessPolicy)
    {
        parent::__construct($registry, CommunityPublication::class);
    }

    public function findBySourceForUpdate(User $author, CommunityPublicationType $type, string $sourceKey): ?CommunityPublication
    {
        return $this->createQueryBuilder('publication')
            ->where('publication.author = :author AND publication.type = :type AND publication.sourceKey = :sourceKey')
            ->setParameter('author', $author)
            ->setParameter('type', $type->value)
            ->setParameter('sourceKey', $sourceKey)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();
    }

    /**
     * @param list<string>|null $types
     * @return array{publications: list<CommunityPublication>, nextCursor: ?int}
     */
    public function findVisibleBatch(User $viewer, ?int $beforeId = null, ?User $member = null, ?\DateTimeImmutable $beforeDate = null, ?array $types = null): array
    {
        if ($types === [] || !$this->accessPolicy->canParticipate($viewer)) {
            return ['publications' => [], 'nextCursor' => null];
        }

        $queryBuilder = $this->createQueryBuilder('publication')
            ->innerJoin('publication.author', 'author')->addSelect('author')
            ->leftJoin('author.profile', 'authorProfile')->addSelect('authorProfile')
            ->andWhere('publication.publishedAt IS NOT NULL')
            ->orderBy('publication.publishedAt', 'DESC')->addOrderBy('publication.id', 'DESC')
            ->setMaxResults(self::BATCH_SIZE + 1);
        $this->accessPolicy->restrictToVisiblePublications($queryBuilder, $viewer);
        if ($types !== null) {
            $queryBuilder->andWhere('publication.type IN (:types)')->setParameter('types', $types);
        }
        if ($member !== null) {
            $queryBuilder->andWhere('publication.author = :member')->setParameter('member', $member);
        }
        if ($beforeId !== null && $beforeDate !== null) {
            $queryBuilder->andWhere('(publication.publishedAt < :beforeDate OR (publication.publishedAt = :beforeDate AND publication.id < :beforeId))')
                ->setParameter('beforeDate', $beforeDate, Types::DATETIME_IMMUTABLE)
                ->setParameter('beforeId', $beforeId);
        } elseif ($beforeId !== null) {
            $queryBuilder->andWhere('publication.id < :beforeId')->setParameter('beforeId', $beforeId);
        }

        /** @var list<CommunityPublication> $publications */
        $publications = $queryBuilder->getQuery()->getResult();
        $nextCursor = null;
        if (count($publications) > self::BATCH_SIZE) {
            array_pop($publications);
            $nextCursor = $publications[self::BATCH_SIZE - 1]->getId();
        }

        return ['publications' => $publications, 'nextCursor' => $nextCursor];
    }
}
