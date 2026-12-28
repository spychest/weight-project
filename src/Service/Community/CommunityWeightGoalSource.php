<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityPublicationType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class CommunityWeightGoalSource implements CommunityPublicationSource
{
    public function __construct(private Connection $connection, private CommunityPublicationType $publicationType)
    {
    }

    public function type(): CommunityPublicationType
    {
        return $this->publicationType;
    }

    public function findEligibleOwners(array $sourceKeys, bool $forUpdate): array
    {
        if ($sourceKeys === []) {
            return [];
        }
        $sql = 'SELECT goal.id, goal.owner_id FROM weight_goal_history goal
            WHERE goal.id IN (?) AND goal.intermediate = ? AND goal.achieved_at IS NOT NULL AND goal.shareable = TRUE
            AND EXISTS (
                SELECT 1 FROM weight_entry entry JOIN profile ON profile.id = entry.profile_id
                WHERE profile.user_id = goal.owner_id AND entry.measured_at <= CURRENT_TIMESTAMP
                AND (goal.eligible_from IS NULL OR entry.measured_at >= goal.eligible_from)
                AND ((goal.direction = -1 AND entry.weight <= goal.target_weight)
                    OR (goal.direction = 1 AND entry.weight >= goal.target_weight)
                    OR (goal.direction = 0 AND entry.weight = goal.target_weight))
            )';
        $rows = $this->connection->fetchAllKeyValue($sql.($forUpdate ? ' FOR UPDATE' : ''),
            [$sourceKeys, (int) ($this->publicationType === CommunityPublicationType::Milestone)], [ArrayParameterType::STRING]);

        return array_map(static fn ($owner): array => [(int) $owner], $rows);
    }
}
