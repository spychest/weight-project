<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class CommunityBlocking
{
    public function __construct(private Connection $database)
    {
    }

    public function block(User $actor, int $memberId): void
    {
        $actorId = $actor->getId();
        if ($actorId === null || $actorId === $memberId) {
            throw new AccessDeniedException();
        }

        $this->database->transactional(function () use ($actorId, $memberId): void {
            // Same lock order as reaction updates, so neither write can bypass an intervening block.
            foreach ([min($actorId, $memberId), max($actorId, $memberId)] as $accountId) {
                if ($this->database->fetchOne(
                    'SELECT id FROM app_user WHERE id = ? AND suspended_at IS NULL AND community_enabled = TRUE
                        AND community_name_change_required = FALSE AND community_suspension_permanent = FALSE
                        AND (community_suspended_until IS NULL OR community_suspended_until <= ?) FOR UPDATE',
                    [$accountId, (new \DateTimeImmutable())->format('Y-m-d H:i:s')],
                ) === false) {
                    throw new AccessDeniedException();
                }
            }
            if ($this->database->fetchOne(
                'SELECT id FROM community_block WHERE blocker_id = ? AND blocked_id = ? FOR UPDATE',
                [$actorId, $memberId],
            ) === false) {
                $this->database->insert('community_block', ['blocker_id' => $actorId, 'blocked_id' => $memberId]);
            }
        });
    }

    public function unblock(User $actor, int $memberId): void
    {
        $actorId = $actor->getId() ?? throw new AccessDeniedException();
        $this->database->transactional(function () use ($actorId, $memberId): void {
            if ($this->database->fetchOne('SELECT id FROM app_user WHERE id = ? FOR UPDATE', [$actorId]) === false) {
                throw new AccessDeniedException();
            }
            $this->database->delete('community_block', ['blocker_id' => $actorId, 'blocked_id' => $memberId]);
        });
    }

    /** @return list<array{id: int, name: string}> */
    public function blockedMembers(User $actor): array
    {
        $members = $this->database->fetchAllAssociative(
            'SELECT member_block.blocked_id, profile.display_name FROM community_block member_block'
            .' LEFT JOIN profile ON profile.user_id = member_block.blocked_id'
            .' WHERE member_block.blocker_id = ? ORDER BY profile.display_name, member_block.blocked_id',
            [$actor->getId()],
        );

        return array_map(static fn (array $member): array => [
            'id' => (int) $member['blocked_id'],
            'name' => trim((string) $member['display_name']) ?: 'Membre',
        ], $members);
    }
}
