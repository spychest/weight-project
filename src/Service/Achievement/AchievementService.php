<?php

declare(strict_types=1);

namespace App\Service\Achievement;

use App\Entity\Profile;
use App\Entity\User;
use App\Community\CommunityPublicationOrigin;
use App\Community\CommunityPublicationType;
use App\Service\Community\CommunityAccessPolicy;
use App\Service\Community\CommunityPublicationService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormInterface;

/**
 * Writes are serialized by the account row. The business change and its
 * achievements commit together, including when a write is retried.
 */
final class AchievementService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly AchievementCatalog $catalog,
        private readonly AchievementHistory $history,
        private readonly CommunityPublicationService $communityPublications,
        private readonly CommunityAccessPolicy $communityAccess,
    ) {
    }

    public function addSubmissionKey(FormInterface $form): void
    {
        $form->add('achievementSubmissionKey', HiddenType::class, [
            'mapped' => false,
            'data' => bin2hex(random_bytes(16)),
        ]);
    }

    public function submissionKey(FormInterface $form): ?string
    {
        if (!$form->has('achievementSubmissionKey')) {
            return null;
        }
        $key = $form->get('achievementSubmissionKey')->getData();

        return is_string($key) && preg_match('/^[a-f0-9]{32}$/D', $key) === 1 ? $key : null;
    }

    /**
     * @param list<string> $conditions
     * @param (\Closure(): ?int)|null $createdActionId
     */
    public function save(
        ?User $user,
        array $conditions = [],
        ?string $cumulativeCondition = null,
        ?\Closure $createdActionId = null,
        ?\DateTimeImmutable $businessDate = null,
        ?float $weight = null,
        ?string $submissionKey = null,
        ?\Closure $beforeFlush = null,
        ?\Closure $afterSave = null,
        CommunityPublicationOrigin $communityOrigin = CommunityPublicationOrigin::LiveEvent,
    ): ?int {
        $requestTime = new \DateTimeImmutable();
        return $this->connection->transactional(function () use ($user, $conditions, $cumulativeCondition, $createdActionId, $businessDate, $weight, $requestTime, $submissionKey, $beforeFlush, $afterSave, $communityOrigin): ?int {
            $userId = $user?->getId();
            $mode = $user?->getAchievementMode();
            if ($userId !== null) {
                $mode = $this->lockAccount($userId);
                if ($submissionKey !== null && $cumulativeCondition !== null) {
                    $existingId = $this->connection->fetchOne(
                        'SELECT action_id FROM achievement_submission WHERE user_id = ? AND condition_key = ? AND submission_key = ?',
                        [$userId, $cumulativeCondition, $submissionKey],
                    );
                    if ($existingId !== false) {
                        $this->entityManager->clear();

                        return (int) $existingId;
                    }
                }
            }

            $beforeFlush?->__invoke();
            $this->entityManager->flush();
            $userId = $user?->getId();
            if ($userId === null) {
                return $createdActionId?->__invoke();
            }

            $toast = $mode === 'enabled';
            $liveUser = $communityOrigin === CommunityPublicationOrigin::LiveEvent ? $user : null;
            $profile = $user->getProfile();
            $actionId = $createdActionId?->__invoke();
            if ($cumulativeCondition !== null && $actionId !== null && $submissionKey !== null) {
                $this->connection->insert('achievement_submission', [
                    'user_id' => $userId, 'condition_key' => $cumulativeCondition,
                    'submission_key' => $submissionKey, 'action_id' => $actionId,
                ]);
            }
            if ($cumulativeCondition !== null && $actionId !== null
                && $this->recordAction($userId, $cumulativeCondition, (string) $actionId) === 1) {
                $this->connection->executeStatement(
                    'INSERT INTO achievement_progress VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE progress_count = progress_count + 1',
                    [$userId, $cumulativeCondition],
                );
                $this->award($userId, $cumulativeCondition, $this->progress($userId, $cumulativeCondition), $requestTime, $toast, $liveUser);
            }

            if ($businessDate !== null && $businessDate->format('Y-m-d') <= $requestTime->format('Y-m-d') && $profile?->getId() !== null
                && $this->progress($userId, 'streak') < 7) {
                $streak = AchievementRules::bestStreak($this->history->journalDays($profile->getId(), $requestTime, $businessDate), $requestTime);
                $this->keepProgress($userId, 'streak', $streak);
                $this->award($userId, 'streak', $streak, $requestTime, $toast, $liveUser);
            }

            if ($weight !== null && $businessDate !== null && $businessDate <= $requestTime && $profile !== null
                && AchievementRules::reachedGoal($profile->getStartingWeight(), $profile->getTargetWeight(), $weight)) {
                $conditions[] = 'goal-reached';
            }

            foreach ($conditions as $condition) {
                $this->award($userId, $condition, 1, $requestTime, $toast, $liveUser);
            }
            $afterSave?->__invoke();

            return $actionId;
        });
    }

    public function browserOrExportAction(User $user, string $condition, CommunityPublicationOrigin $communityOrigin = CommunityPublicationOrigin::LiveEvent): void
    {
        $this->connection->transactional(function () use ($user, $condition, $communityOrigin): void {
            $userId = $user->getId();
            if ($userId !== null) {
                $mode = $this->lockAccount($userId);
                if ($mode !== '') {
                    $liveUser = $communityOrigin === CommunityPublicationOrigin::LiveEvent ? $user : null;
                    $this->award($userId, $condition, 1, new \DateTimeImmutable(), $mode === 'enabled', $liveUser);
                }
            }
        });
    }

    public function changeMode(User $user, string $mode): void
    {
        $this->connection->transactional(function () use ($user, $mode): void {
            $userId = $user->getId() ?? throw new \LogicException('Un compte enregistré est requis.');
            $this->lockAccount($userId);
            $user->setAchievementMode($mode);
            $this->entityManager->flush();
            $this->connection->update('achievement_unlock', ['pending_toast' => 0, 'pending_share_suggestion' => 0], ['user_id' => $userId]);
        });
    }

    public function lockAccount(int $userId): string
    {
        return (string) $this->connection->fetchOne('SELECT achievement_mode FROM app_user WHERE id = ? FOR UPDATE', [$userId]);
    }

    public function recordAction(int $userId, string $condition, string $actionKey): int
    {
        return (int) $this->connection->executeStatement(
            'INSERT INTO achievement_action VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE action_key = VALUES(action_key)',
            [$userId, $condition, $actionKey],
        );
    }

    public function keepProgress(int $userId, string $condition, int $count): void
    {
        $this->connection->executeStatement(
            'INSERT INTO achievement_progress VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE progress_count = GREATEST(progress_count, VALUES(progress_count))',
            [$userId, $condition, $count],
        );
    }

    public function progress(int $userId, string $condition): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT progress_count FROM achievement_progress WHERE user_id = ? AND condition_key = ?', [$userId, $condition],
        );
    }

    public function award(int $userId, string $condition, int $count, \DateTimeImmutable $date, bool $toast = false, ?User $liveUser = null): void
    {
        foreach ($this->catalog->forCondition($condition) as $definition) {
            if ($count >= $definition['threshold']) {
                $id = $definition['id'];
                if ($this->insertUnlock($userId, $id, $date->format('Y-m-d H:i:s'), $toast) && $liveUser !== null) {
                    $this->shareNewUnlock($liveUser, $id, $toast);
                }
            }
        }
    }

    public function insertUnlock(int $userId, string $id, string $date, bool $toast = false): bool
    {
        if ($this->connection->fetchOne(
            'SELECT 1 FROM achievement_unlock WHERE user_id = ? AND achievement_id = ? FOR UPDATE', [$userId, $id],
        ) !== false) {
            return false;
        }
        $this->connection->executeStatement(
            'INSERT INTO achievement_unlock (user_id, achievement_id, unlocked_at, pending_toast) VALUES (?, ?, ?, ?)',
            [$userId, $id, $date, (int) $toast],
        );

        return true;
    }

    private function shareNewUnlock(User $user, string $id, bool $toast): void
    {
        $type = CommunityPublicationType::Achievement;
        $publication = $this->communityPublications->publishAutomatically($user, $type, $id, CommunityPublicationOrigin::LiveEvent);
        if ($publication === null && $toast && $this->communityAccess->canSuggestAchievementSharing($user)
            && $this->communityPublications->preview($user, $type, $id)['state'] === 'share') {
            $this->connection->update('achievement_unlock', ['pending_share_suggestion' => 1], ['user_id' => $user->getId(), 'achievement_id' => $id]);
        }
    }

    /** @return list<string> */
    public function profileConditions(Profile $profile, bool $nicknameChanged, bool $avatarUploaded, bool $goalChanged): array
    {
        $conditions = [];
        if ($nicknameChanged) {
            $conditions[] = 'nickname';
        }
        if ($avatarUploaded) {
            $conditions[] = 'avatar';
        }
        if ($profile->getTargetWeight() !== null) {
            $conditions[] = 'goal-defined';
            if ($goalChanged && $profile->getId() !== null) {
                $latestWeight = $this->connection->fetchOne(
                    'SELECT weight FROM weight_entry WHERE profile_id = ? AND measured_at < ? ORDER BY measured_at DESC, id DESC LIMIT 1',
                    [$profile->getId(), (new \DateTimeImmutable('tomorrow'))->format('Y-m-d')],
                );
                if (is_numeric($latestWeight) && AchievementRules::reachedGoal($profile->getStartingWeight(), $profile->getTargetWeight(), (float) $latestWeight)) {
                    $conditions[] = 'goal-reached';
                }
            }
        }

        return $conditions;
    }
}
