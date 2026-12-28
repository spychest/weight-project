<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityReactionType;
use App\Entity\CommunityPublication;
use App\Entity\User;
use App\Repository\CommunityReactionRepository;

/**
 * @phpstan-type ReactionSummary array{buttons: list<array{type: string, label: string, count: int, selected: bool}>, names: list<string>, others: int}
 */
final readonly class CommunityReactionView
{
    public function __construct(private CommunityReactionRepository $reactions)
    {
    }

    /** @param list<int> $publicationIds
     *  @return array<int, ReactionSummary>
     */
    public function summaries(User $viewer, array $publicationIds): array
    {
        if ($publicationIds === []) {
            return [];
        }
        $counts = $this->reactions->countVisibleByType($viewer, $publicationIds);
        $selected = $this->reactions->selectedTypes($viewer, $publicationIds);
        $participants = $this->reactions->participantSummaries($viewer, $publicationIds);
        $summaries = [];
        foreach ($publicationIds as $id) {
            $buttons = [];
            foreach (CommunityReactionType::cases() as $type) {
                $buttons[] = [
                    'type' => $type->value,
                    'label' => $type->label(),
                    'count' => $counts[$id][$type->value] ?? 0,
                    'selected' => in_array($type->value, $selected[$id] ?? [], true),
                ];
            }
            $summaries[$id] = ['buttons' => $buttons] + ($participants[$id] ?? ['names' => [], 'others' => 0]);
        }

        return $summaries;
    }

    /** @return array{participants: list<array{id: int, name: string, hasAvatar: bool}>, next: ?int} */
    public function participants(User $viewer, CommunityPublication $publication, CommunityReactionType $type, int $afterId): array
    {
        $rows = $this->reactions->participantPage($viewer, $publication, $type, $afterId);
        $hasMore = count($rows) > 20;
        if ($hasMore) {
            array_pop($rows);
        }
        $participants = [];
        foreach ($rows as $row) {
            $participants[] = [
                'id' => $row['userId'],
                'name' => trim($row['displayName'] ?? '') ?: 'Membre',
                'hasAvatar' => $row['avatarFilename'] !== null || $row['googleAvatarUrl'] !== null,
            ];
        }

        return ['participants' => $participants, 'next' => $hasMore ? $rows[19]['reactionId'] : null];
    }
}
