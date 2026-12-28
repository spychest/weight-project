<?php

declare(strict_types=1);

namespace App\Service\Achievement;

use App\Entity\User;
use App\Community\CommunityPublicationType;
use App\Repository\CommunityPublicationRepository;
use App\Service\Community\CommunityAccessPolicy;
use App\Service\Community\CommunityAchievementSource;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\Asset\Packages;

final class AchievementView
{
    public function __construct(
        private readonly Connection $connection,
        private readonly AchievementCatalog $catalog,
        private readonly AchievementService $achievements,
        private readonly Packages $assets,
        private readonly CommunityPublicationRepository $publications,
        private readonly CommunityAchievementSource $communitySource,
        private readonly CommunityAccessPolicy $communityAccess,
        private readonly UrlGeneratorInterface $urls,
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
        $shares = [];
        if ($this->communityAccess->canShareManually($user, CommunityPublicationType::Achievement) && $dates !== []) {
            foreach ($this->publications->findBy(['author' => $user, 'type' => CommunityPublicationType::Achievement]) as $publication) {
                $shares[$publication->getSourceKey()] = $publication;
            }
        }
        foreach ($definitions as $id => $definition) {
            $date = $dates[$id] ?? null;
            if (($filter === 'unlocked' && $date === null) || ($filter === 'locked' && $date !== null)) {
                continue;
            }
            $concealed = $date === null && ($definition['hidden'] ?? false);
            $share = $shares[$id] ?? null;
            $shareAction = null;
            if ($date !== null && $this->communityAccess->canShareManually($user, CommunityPublicationType::Achievement) && $this->communitySource->card($id) !== null) {
                $shareAction = match ($share?->getState()) {
                    \App\Community\CommunityPublicationState::Withdrawn, \App\Community\CommunityPublicationState::Moderated => ['label' => 'Déjà partagé', 'url' => null],
                    \App\Community\CommunityPublicationState::Visible => ['label' => 'Voir la publication', 'url' => $this->urls->generate('app_community_publication_show', ['id' => $share->getId(), 'format' => 'html'])],
                    null => ['label' => 'Partager', 'url' => $this->shareUrl($id)],
                    default => null,
                };
            }
            $categories[$definition['category']][] = [
                'title' => $concealed ? 'Succès caché' : $definition['title'],
                'description' => $concealed ? 'Découvrez ce succès en explorant Weight Project.' : $definition[$date === null ? 'lockedDescription' : 'description'],
                'illustration' => $concealed ? 'images/achievements/hidden.svg' : $definition['illustration'],
                'date' => $date,
                'progress' => !$concealed && isset($definition['unit']) ? min((int) ($progress[$definition['condition']] ?? 0), $definition['threshold']) : null,
                'threshold' => $definition['threshold'],
                'unit' => $definition['unit'] ?? '',
                'shareAction' => $shareAction,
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

    /** @return list<array{title: string, illustration: string, date: string, shareUrl?: string}> */
    public function consumeToasts(User $user): array
    {
        $userId = $user->getId();
        if ($userId === null || $user->getAchievementMode() !== 'enabled') {
            return [];
        }

        return $this->connection->transactional(function () use ($userId, $user): array {
            if ($this->achievements->lockAccount($userId) !== 'enabled') {
                return [];
            }
            $rows = $this->connection->fetchAllAssociativeIndexed(
                'SELECT achievement_id, unlocked_at, pending_share_suggestion FROM achievement_unlock WHERE user_id = ? AND pending_toast = 1 ORDER BY unlocked_at, achievement_id',
                [$userId],
            );
            if ($rows !== []) {
                $this->connection->update('achievement_unlock', ['pending_toast' => 0, 'pending_share_suggestion' => 0], ['user_id' => $userId, 'pending_toast' => 1]);
            }
            $results = [];
            $canSuggest = $this->communityAccess->canSuggestAchievementSharing($user);
            $definitions = $this->catalog->all();
            foreach ($rows as $id => $row) {
                if (!isset($definitions[$id])) {
                    continue;
                }
                $result = ['title' => $definitions[$id]['title'], 'illustration' => $this->assets->getUrl($definitions[$id]['illustration']), 'date' => $row['unlocked_at']];
                if ($canSuggest && (bool) $row['pending_share_suggestion'] && $this->communitySource->card($id) !== null
                    && $this->publications->findOneBy(['author' => $user, 'type' => CommunityPublicationType::Achievement, 'sourceKey' => $id]) === null) {
                    $result['shareUrl'] = $this->shareUrl($id);
                }
                $results[] = $result;
            }

            return $results;
        });
    }

    private function shareUrl(string $id): string
    {
        return $this->urls->generate('app_community_publication_preview', ['type' => 'achievement', 'sourceKey' => $id, 'format' => 'html']);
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
