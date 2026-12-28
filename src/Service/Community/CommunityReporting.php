<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityModerationEvent;
use App\Community\CommunityReportReason;
use App\Entity\User;
use App\Repository\CommunityPublicationRepository;
use App\Repository\UserRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class CommunityReporting
{
    public function __construct(
        private EntityManagerInterface $manager,
        private UserRepository $users,
        private CommunityPublicationRepository $publications,
        private CommunityAccessPolicy $access,
        private CommunityPublicationProjection $projection,
        private EventDispatcherInterface $events,
        private CommunityNotificationWriter $notifications,
    ) {
    }

    public function report(User $reporter, string $targetType, int $targetId, CommunityReportReason $reason): void
    {
        if (!in_array($targetType, ['profile', 'publication'], true) || !$reason->appliesTo($targetType)) {
            throw new \InvalidArgumentException('Ce motif ne s’applique pas au signalement.');
        }

        $publication = $targetType === 'publication' ? $this->publications->find($targetId) : null;
        $member = $targetType === 'profile' ? $this->users->find($targetId) : $publication?->getAuthor();
        $memberId = $member?->getId();
        $reporterId = $reporter->getId();
        if ($member === null || $memberId === null || $reporterId === null || $memberId === $reporterId) {
            throw new AccessDeniedException();
        }

        $database = $this->manager->getConnection();
        $event = $database->transactional(function () use ($database, $reporter, $reporterId, $member, $memberId, $publication, $targetType, $targetId, $reason): ?CommunityModerationEvent {
            $accounts = [$reporterId => $reporter, $memberId => $member];
            ksort($accounts, SORT_NUMERIC);
            foreach ($accounts as $accountId => $account) {
                if ($database->fetchOne('SELECT id FROM app_user WHERE id = ? FOR UPDATE', [$accountId]) === false) {
                    throw new AccessDeniedException();
                }
                $this->manager->refresh($account, LockMode::PESSIMISTIC_WRITE);
            }
            if (!$this->access->canViewProfile($reporter, $member, forUpdate: true)) {
                throw new AccessDeniedException();
            }
            if ($publication !== null) {
                $current = $this->publications->findBySourceForUpdate($member, $publication->getType(), $publication->getSourceKey());
                if ($current === null || $current->getId() !== $targetId) {
                    throw new AccessDeniedException();
                }
                $this->manager->refresh($current, LockMode::PESSIMISTIC_WRITE);
                if (!$this->access->canRead($reporter, $current, forUpdate: true)
                    || $this->projection->forSource($member, $current->getType(), $current->getSourceKey(), forUpdate: true) === null) {
                    throw new AccessDeniedException();
                }
            }
            $identity = ['reporter_id' => $reporterId, 'target_type' => $targetType, 'target_id' => $targetId];
            if ($database->fetchOne('SELECT 1 FROM community_report_uniqueness WHERE reporter_id = ? AND target_type = ? AND target_id = ? FOR UPDATE', array_values($identity)) !== false) {
                return null;
            }
            $caseId = $database->fetchOne(
                'SELECT id FROM community_moderation_case WHERE target_type = ? AND target_id = ? AND resolved_at IS NULL FOR UPDATE',
                [$targetType, $targetId],
            );
            $opened = $caseId === false;
            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            if ($opened) {
                $database->insert('community_moderation_case', ['member_id' => $memberId, 'target_type' => $targetType, 'target_id' => $targetId, 'opened_at' => $now]);
                $caseId = $database->lastInsertId();
            }
            $database->insert('community_report_uniqueness', $identity + ['member_id' => $memberId]);
            $database->insert('community_report', ['case_id' => $caseId, 'reporter_id' => $reporterId, 'reason' => $reason->value, 'filed_at' => $now]);

            if (!$opened) {
                return null;
            }
            $event = new CommunityModerationEvent('report_opened', $memberId, (int) $caseId);
            $this->notifications->moderation($event);

            return $event;
        });
        if ($event !== null) {
            $this->events->dispatch($event);
        }
    }
}
