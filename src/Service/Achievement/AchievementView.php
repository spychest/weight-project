<?php

declare(strict_types=1);

namespace App\Service\Achievement;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\Asset\Packages;

final class AchievementView
{
    public function __construct(
        private readonly Connection $connection,
        private readonly AchievementCatalog $catalog,
        private readonly AchievementService $achievements,
        private readonly Packages $assets,
    ) {
    }

    /** @return array<string, mixed> */
    public function page(User $user, string $filter): array
    {
        $filter = in_array($filter, ['unlocked', 'locked'], true) ? $filter : '';
        $dates = $this->connection->fetchAllKeyValue('SELECT achievement_id, unlocked_at FROM achievement_unlock WHERE user_id = ?', [$user->getId()]);
        $progress = $this->connection->fetchAllKeyValue('SELECT condition_key, progress_count FROM achievement_progress WHERE user_id = ?', [$user->getId()]);
        $categories = [];
        $definitions = $this->catalog->all();
        foreach ($definitions as $id => $definition) {
            $date = $dates[$id] ?? null;
            if (($filter === 'unlocked' && $date === null) || ($filter === 'locked' && $date !== null)) {
                continue;
            }
            $concealed = $date === null && ($definition['hidden'] ?? false);
            $categories[$definition['category']][] = [
                'title' => $concealed ? 'Succès caché' : $definition['title'],
                'description' => $concealed ? 'Découvrez ce succès en explorant Weight Project.' : $definition[$date === null ? 'lockedDescription' : 'description'],
                'illustration' => $concealed ? 'images/achievements/hidden.svg' : $definition['illustration'],
                'date' => $date,
                'progress' => !$concealed && isset($definition['unit']) ? min((int) ($progress[$definition['condition']] ?? 0), $definition['threshold']) : null,
                'threshold' => $definition['threshold'],
                'unit' => $definition['unit'] ?? '',
            ];
        }
        $unlocked = count(array_intersect_key($dates, $definitions));

        return ['categories' => $categories, 'filter' => $filter, 'unlocked' => $unlocked, 'total' => count($definitions)];
    }

    /** @return list<array{title: string, illustration: string, date: string}> */
    public function recent(User $user): array
    {
        if ($user->getAchievementMode() === 'hidden') {
            return [];
        }

        $rows = $this->connection->fetchAllKeyValue(
            'SELECT achievement_id, unlocked_at FROM achievement_unlock WHERE user_id = ? ORDER BY unlocked_at DESC, achievement_id LIMIT 3',
            [$user->getId()],
        );

        return $this->describeUnlocks($rows);
    }

    /** @return list<array{title: string, illustration: string, date: string}> */
    public function consumeToasts(User $user): array
    {
        $userId = $user->getId();
        if ($userId === null || $user->getAchievementMode() !== 'enabled') {
            return [];
        }

        return $this->connection->transactional(function () use ($userId): array {
            if ($this->achievements->lockAccount($userId) !== 'enabled') {
                return [];
            }
            $rows = $this->connection->fetchAllKeyValue(
                'SELECT achievement_id, unlocked_at FROM achievement_unlock WHERE user_id = ? AND pending_toast = 1 ORDER BY unlocked_at, achievement_id',
                [$userId],
            );
            if ($rows !== []) {
                $this->connection->update('achievement_unlock', ['pending_toast' => 0], ['user_id' => $userId, 'pending_toast' => 1]);
            }

            return $this->describeUnlocks($rows);
        });
    }

    /** @param array<string, string> $rows
     *  @return list<array{title: string, illustration: string, date: string}>
     */
    private function describeUnlocks(array $rows): array
    {
        $definitions = $this->catalog->all();
        $results = [];
        foreach ($rows as $id => $date) {
            if (isset($definitions[$id])) {
                $results[] = [
                    'title' => $definitions[$id]['title'],
                    'illustration' => $this->assets->getUrl($definitions[$id]['illustration']),
                    'date' => $date,
                ];
            }
        }

        return $results;
    }
}
