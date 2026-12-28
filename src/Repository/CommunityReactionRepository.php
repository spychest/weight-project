<?php

declare(strict_types=1);

namespace App\Repository;

use App\Community\CommunityPublicationState;
use App\Community\CommunityReactionType;
use App\Entity\CommunityPublication;
use App\Entity\CommunityReaction;
use App\Entity\User;
use App\Service\Community\CommunityAccessPolicy;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CommunityReaction> */
final class CommunityReactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly CommunityAccessPolicy $accessPolicy)
    {
        parent::__construct($registry, CommunityReaction::class);
    }

    /**
     * @param list<int> $publicationIds
     * @return array<int, array<string, int>>
     */
    public function countVisibleByType(User $viewer, array $publicationIds): array
    {
        if ($publicationIds === [] || !$this->accessPolicy->canParticipate($viewer)) {
            return [];
        }

        $queryBuilder = $this->createQueryBuilder('reaction')
            ->select('publication.id AS publicationId', 'reaction.type AS reactionType', 'COUNT(reaction.id) AS total')
            ->innerJoin('reaction.publication', 'publication')
            ->innerJoin('publication.author', 'author')
            ->innerJoin('reaction.user', 'reactor')
            ->andWhere('publication.id IN (:publicationIds)')->setParameter('publicationIds', $publicationIds)
            ->groupBy('publication.id', 'reaction.type');
        $this->accessPolicy->restrictToVisiblePublications($queryBuilder, $viewer);
        $this->accessPolicy->restrictToVisibleMembers($queryBuilder, 'reactor', $viewer);

        $counts = [];
        foreach ($queryBuilder->getQuery()->getScalarResult() as $row) {
            $counts[(int) $row['publicationId']][$row['reactionType']] = (int) $row['total'];
        }

        return $counts;
    }

    /** @param list<int> $publicationIds
     *  @return array<int, list<string>>
     */
    public function selectedTypes(User $viewer, array $publicationIds): array
    {
        $query = $this->createQueryBuilder('reaction')->select('publication.id AS publicationId', 'reaction.type AS reactionType')
            ->innerJoin('reaction.publication', 'publication')->innerJoin('publication.author', 'author')
            ->where('reaction.publication IN (:ids) AND reaction.user = :viewer')
            ->setParameter('ids', $publicationIds)->setParameter('viewer', $viewer);
        $this->accessPolicy->restrictToVisiblePublications($query, $viewer);
        $selected = [];
        foreach ($query->getQuery()->getScalarResult() as $row) {
            $selected[(int) $row['publicationId']][] = $row['reactionType'];
        }

        return $selected;
    }

    /** @param list<int> $publicationIds
     *  @return array<int, array{names: list<string>, others: int}>
     */
    public function participantSummaries(User $viewer, array $publicationIds): array
    {
        // Rank each member by their first remaining reaction, with legacy undated rows first.
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "WITH member_reactions AS (
                SELECT r.publication_id, r.user_id, r.reacted_at, r.id,
                    ROW_NUMBER() OVER (PARTITION BY r.publication_id, r.user_id
                        ORDER BY CASE WHEN r.reacted_at IS NULL THEN 0 ELSE 1 END, r.reacted_at, r.id) AS member_rank
                FROM community_reaction r
                JOIN app_user reactor ON reactor.id = r.user_id
                JOIN community_publication publication ON publication.id = r.publication_id
                JOIN app_user author ON author.id = publication.author_id
                WHERE r.publication_id IN (:ids) AND publication.state = :visible
                    AND ".$this->accessPolicy->visibleMemberSql('reactor')."
                    AND ".$this->accessPolicy->visibleMemberSql('author')."
            ), ranked_members AS (
                SELECT publication_id, user_id, COUNT(*) OVER (PARTITION BY publication_id) AS total,
                    ROW_NUMBER() OVER (PARTITION BY publication_id
                        ORDER BY CASE WHEN reacted_at IS NULL THEN 0 ELSE 1 END, reacted_at, id) AS position
                FROM member_reactions WHERE member_rank = 1
            )
            SELECT ranked.publication_id, ranked.total, profile.display_name
            FROM ranked_members ranked LEFT JOIN profile ON profile.user_id = ranked.user_id
            WHERE ranked.position <= 3 ORDER BY ranked.publication_id, ranked.position",
            ['ids' => $publicationIds, 'viewer' => $viewer->getId(), 'visible' => CommunityPublicationState::Visible->value,
                'communityNow' => new \DateTimeImmutable()],
            ['ids' => ArrayParameterType::INTEGER, 'communityNow' => \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE],
        );
        $summaries = [];
        foreach ($rows as $row) {
            $id = (int) $row['publication_id'];
            $summaries[$id]['names'][] = trim((string) $row['display_name']) ?: 'Membre';
            $summaries[$id]['others'] = max(0, (int) $row['total'] - 3);
        }

        return $summaries;
    }

    /** @return list<array{reactionId: int, userId: int, displayName: ?string, avatarFilename: ?string, googleAvatarUrl: ?string}> */
    public function participantPage(User $viewer, CommunityPublication $publication, CommunityReactionType $type, int $afterId): array
    {
        $query = $this->createQueryBuilder('reaction')
            ->select('reaction.id AS reactionId', 'reactor.id AS userId', 'profile.displayName', 'profile.avatarFilename', 'profile.googleAvatarUrl')
            ->innerJoin('reaction.user', 'reactor')->leftJoin('reactor.profile', 'profile')
            ->innerJoin('reaction.publication', 'publication')->innerJoin('publication.author', 'author')
            ->where('reaction.publication = :publication AND reaction.type = :type AND reaction.id > :afterId')
            ->setParameter('publication', $publication)->setParameter('type', $type->value)->setParameter('afterId', $afterId)
            ->orderBy('reaction.id', 'ASC')->setMaxResults(21);
        $this->accessPolicy->restrictToVisiblePublications($query, $viewer);
        $this->accessPolicy->restrictToVisibleMembers($query, 'reactor', $viewer);

        return $query->getQuery()->getArrayResult();
    }

    public function findByTypeForUpdate(CommunityPublication $publication, User $user, CommunityReactionType $type): ?CommunityReaction
    {
        return $this->createQueryBuilder('reaction')
            ->where('reaction.publication = :publication AND reaction.user = :user AND reaction.type = :type')
            ->setParameter('publication', $publication)
            ->setParameter('user', $user)
            ->setParameter('type', $type->value)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();
    }

    public function removeForPublication(CommunityPublication $publication): void
    {
        // Locking reads also see reactions committed after an outer transaction's snapshot.
        $reactions = $this->createQueryBuilder('reaction')
            ->where('reaction.publication = :publication')->setParameter('publication', $publication)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getResult();
        foreach ($reactions as $reaction) {
            $this->getEntityManager()->remove($reaction);
        }
    }
}
