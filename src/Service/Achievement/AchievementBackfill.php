<?php

declare(strict_types=1);

namespace App\Service\Achievement;

use App\Entity\User;
use Doctrine\DBAL\Connection;

final class AchievementBackfill
{
    public function __construct(
        private readonly Connection $connection,
        private readonly AchievementService $achievements,
        private readonly AchievementCatalog $catalog,
        private readonly AchievementHistory $history,
    ) {
    }

    public function initialize(User $user, bool $restoringBackup = false): void
    {
        $userId = $user->getId();
        if ($userId === null) {
            return;
        }

        $this->connection->transactional(function () use ($user, $userId, $restoringBackup): void {
            if ($this->achievements->lockAccount($userId) === ''
                || (!$restoringBackup && $this->achievements->progress($userId, 'initialized') > 0)) {
                return;
            }

            $today = new \DateTimeImmutable();
            $this->achievements->award($userId, 'registered', 1, $user->getCreatedAt());
            foreach ($user->getIdentities() as $identity) {
                if ($identity->getProvider() === 'google') {
                    $this->achievements->award($userId, 'google', 1, $identity->getCreatedAt());
                }
            }
            if ($user->isDarkModeEnabled()) {
                $this->achievements->award($userId, 'dark-mode', 1, $today);
            }
            if ($user->getLastNotificationSentAt() !== null || ($user->isNotificationsEnabled() && !$user->getPushSubscriptions()->isEmpty())) {
                $this->achievements->award($userId, 'reminders', 1, $today);
            }

            $profile = $user->getProfile();
            $profileId = $profile?->getId();
            if ($profile !== null && $profileId !== null) {
                foreach (AchievementHistory::CUMULATIVE_SOURCES as $condition => [$table]) {
                    // A pesée has no technical creation timestamp.
                    $timestamp = $condition === 'weights' ? 'NULL' : 'entry.created_at';
                    $legacyRows = $this->connection->fetchAllAssociative(
                        "SELECT entry.id, $timestamp AS action_date FROM $table entry
                         WHERE entry.profile_id = ? AND NOT EXISTS (
                             SELECT 1 FROM achievement_action recorded
                             WHERE recorded.user_id = ? AND recorded.condition_key = ?
                             AND recorded.action_key = CAST(entry.id AS CHAR)
                         ) ORDER BY action_date, entry.id",
                        [$profileId, $userId, $condition],
                    );
                    $count = $this->achievements->progress($userId, $condition);
                    foreach ($this->catalog->forCondition($condition) as $definition) {
                        $thresholdIndex = $definition['threshold'] - ($restoringBackup ? 0 : $count) - 1;
                        if ($thresholdIndex < count($legacyRows)) {
                            $datedAt = $count === 0 ? ($legacyRows[$thresholdIndex]['action_date'] ?? null) : null;
                            $this->achievements->insertUnlock($userId, $definition['id'], $datedAt ?? $today->format('Y-m-d H:i:s'));
                        }
                    }
                    $mergedCount = $restoringBackup ? max($count, count($legacyRows)) : $count + count($legacyRows);
                    $this->achievements->keepProgress($userId, $condition, $mergedCount);
                    foreach ($legacyRows as $row) {
                        $this->achievements->recordAction($userId, $condition, (string) $row['id']);
                    }
                }

                $streakDays = AchievementRules::streakThresholdDays($this->history->journalDays($profileId, $today), $today);
                $this->achievements->keepProgress($userId, 'streak', $streakDays === [] ? 0 : max(array_keys($streakDays)));
                foreach ($this->catalog->forCondition('streak') as $definition) {
                    if (isset($streakDays[$definition['threshold']])) {
                        $this->achievements->insertUnlock($userId, $definition['id'], $streakDays[$definition['threshold']].' 00:00:00');
                    }
                }
                if ($profile->getAvatarFilename() !== null) {
                    $this->achievements->award($userId, 'avatar', 1, $today);
                }
                if ($profile->getTargetWeight() !== null) {
                    $this->achievements->award($userId, 'goal-defined', 1, $today);
                    $reachedAt = $this->history->firstReachedGoal($profile, $today);
                    if ($reachedAt !== null) {
                        $this->achievements->award($userId, 'goal-reached', 1, new \DateTimeImmutable($reachedAt));
                    }
                }

                foreach ([
                    'recipe-published' => 'SELECT MIN(created_at) FROM recipe WHERE profile_id = ?',
                    'motivation' => 'SELECT MIN(created_at) FROM motivation_point WHERE profile_id = ?',
                    'favorite-meal' => 'SELECT MIN(created_at) FROM favorite_meal WHERE profile_id = ?',
                    'shopping-list' => 'SELECT MIN(created_at) FROM shopping_list WHERE profile_id = ?',
                    'shopping-completed' => 'SELECT MIN(updated_at) FROM shopping_list WHERE profile_id = ? AND active = 0',
                    'shopping-recipe' => 'SELECT MIN(list.last_recipe_added_at) FROM shopping_list list JOIN shopping_list_recipe selection ON selection.shopping_list_id = list.id WHERE list.profile_id = ?',
                ] as $condition => $query) {
                    $date = $this->connection->fetchOne($query, [$profileId]);
                    if (is_string($date)) {
                        $this->achievements->award($userId, $condition, 1, $condition === 'shopping-recipe' ? $today : new \DateTimeImmutable($date));
                    }
                }
            }
            $this->achievements->keepProgress($userId, 'initialized', 1);
        });
    }
}
