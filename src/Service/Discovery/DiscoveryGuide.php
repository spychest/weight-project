<?php

declare(strict_types=1);

namespace App\Service\Discovery;

use App\Entity\User;
use App\Service\Achievement\AchievementHistory;
use App\Service\Achievement\AchievementService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @phpstan-type GuideState array{hidden: bool, finishedAt: ?string, accessible: int, ignored: list<string>, evidence: list<string>, initialized: bool}
 */
final class DiscoveryGuide
{
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly AchievementService $achievements,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function view(User $user, bool $dashboard = false): ?array
    {
        $userId = (int) $user->getId();
        $state = $this->load($userId);
        if ($dashboard && ($state['hidden'] || $state['finishedAt'] !== null)) {
            return null;
        }
        if (!$state['initialized']) {
            $state = $this->connection->transactional(function () use ($user, $userId): array {
                $this->lockAccount($userId);

                return $this->initialize($user, $this->load($userId));
            });
        }

        return $this->summarize($userId, $state) + ['hidden' => $state['hidden'], 'finishedAt' => $state['finishedAt']];
    }

    public function changeVisibility(User $user, bool $hidden): void
    {
        $this->connection->transactional(function () use ($user, $hidden): void {
            $userId = (int) $user->getId();
            $this->lockAccount($userId);
            $state = $this->load($userId);
            $state['hidden'] = $hidden;
            $this->store($userId, $state);
        });
    }

    /** @return array{hidden: bool, finishedAt: ?string} */
    public function visibility(User $user): array
    {
        $state = $this->load((int) $user->getId());

        return ['hidden' => $state['hidden'], 'finishedAt' => $state['finishedAt']];
    }

    public function changeMission(User $user, string $mission, bool $ignore): void
    {
        $this->connection->transactional(function () use ($user, $mission, $ignore): void {
            $userId = (int) $user->getId();
            $this->lockAccount($userId);
            $state = $this->initialize($user, $this->load($userId));
            $summary = $this->summarize($userId, $state);
            $stage = DiscoveryCatalog::MISSIONS[$mission][0] ?? null;
            if ($stage === null || $stage > $summary['accessible']) {
                throw new ConflictHttpException('Cette mission n’est pas encore accessible.');
            }
            if ($summary['stages'][$stage]['missions'][$mission]['state'] === 'realized') {
                return;
            }
            if ($ignore === in_array($mission, $state['ignored'], true)) {
                return;
            }

            $state['ignored'] = array_values(array_diff($state['ignored'], [$mission]));
            if ($ignore) {
                $state['ignored'][] = $mission;
            }
            // Remember what was accessible before a previously ignored mission is reactivated.
            $state['accessible'] = DiscoveryProgress::summarize(
                $this->realizedFromSummary($summary), $state['ignored'], $summary['accessible'],
            )['accessible'];
            $this->store($userId, $state);
        });
    }

    public function finish(User $user): void
    {
        $this->connection->transactional(function () use ($user): void {
            $userId = (int) $user->getId();
            $mode = $this->lockAccount($userId);
            $state = $this->initialize($user, $this->load($userId));
            if ($state['finishedAt'] !== null) {
                return;
            }
            if ($this->summarize($userId, $state)['current'] !== null) {
                throw new ConflictHttpException('Traite d’abord les onze missions du guide.');
            }
            $finishedAt = new \DateTimeImmutable();
            $state['finishedAt'] = $finishedAt->format('Y-m-d H:i:s');
            $state['accessible'] = count(DiscoveryCatalog::STAGES);
            $this->store($userId, $state);
            $this->achievements->award($userId, DiscoveryCatalog::FINAL_ACHIEVEMENT, 1, $finishedAt, $mode === 'enabled', $user);
        });
    }

    public function saveNewMilestone(User $user): void
    {
        $this->connection->transactional(function () use ($user): void {
            $userId = (int) $user->getId();
            $this->lockAccount($userId);
            $this->entityManager->flush();
            $state = $this->load($userId);
            if (!in_array('milestone', $state['evidence'], true)) {
                $state['evidence'][] = 'milestone';
                $this->store($userId, $state);
            }
        });
    }

    /** @return GuideState */
    public function snapshot(User $user): array
    {
        return $this->connection->transactional(function () use ($user): array {
            $userId = (int) $user->getId();
            $this->lockAccount($userId);
            $state = $this->initialize($user, $this->load($userId));
            $summary = $this->summarize($userId, $state);
            $state['accessible'] = $summary['accessible'];
            $state['evidence'] = $this->realizedFromSummary($summary);
            $state['ignored'] = array_values(array_diff($state['ignored'], $state['evidence']));

            return $state;
        });
    }

    /** @param GuideState $snapshot */
    public function restore(User $user, array $snapshot): void
    {
        $userId = (int) $user->getId();
        $state = $this->load($userId);
        $state['hidden'] = $snapshot['hidden'];
        $state['finishedAt'] ??= $snapshot['finishedAt'];
        $state['accessible'] = max($state['accessible'], $snapshot['accessible']);
        $state['evidence'] = array_values(array_unique([...$state['evidence'], ...$snapshot['evidence']]));
        $state['ignored'] = $snapshot['ignored'];
        if ($state['finishedAt'] !== null) {
            $state['accessible'] = count(DiscoveryCatalog::STAGES);
            $this->achievements->award($userId, DiscoveryCatalog::FINAL_ACHIEVEMENT, 1, new \DateTimeImmutable($state['finishedAt']));
        }
        $this->store($userId, $state);
    }

    public function refreshRestoredEvidence(User $user): void
    {
        $state = $this->load((int) $user->getId());
        $state['initialized'] = false;
        $this->initialize($user, $state);
    }

    private function lockAccount(int $userId): string
    {
        $mode = $this->achievements->lockAccount($userId);
        if ($mode === '') {
            throw new NotFoundHttpException();
        }

        return $mode;
    }

    /** @return GuideState */
    private function load(int $userId): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM discovery_guide WHERE user_id = ?', [$userId]);

        return [
            'hidden' => (bool) ($row['hidden'] ?? false), 'finishedAt' => $row['finished_at'] ?? null,
            'accessible' => (int) ($row['accessible_stage'] ?? 1), 'initialized' => (bool) ($row['initialized'] ?? false),
            'ignored' => json_decode($row['ignored'] ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'evidence' => json_decode($row['evidence'] ?? '[]', true, flags: JSON_THROW_ON_ERROR),
        ];
    }

    /** @param GuideState $state */
    private function store(int $userId, array $state): void
    {
        $this->connection->executeStatement(
            'INSERT INTO discovery_guide (user_id, hidden, finished_at, accessible_stage, ignored, evidence, initialized)
             VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE hidden = VALUES(hidden), finished_at = VALUES(finished_at),
             accessible_stage = VALUES(accessible_stage), ignored = VALUES(ignored), evidence = VALUES(evidence), initialized = VALUES(initialized)',
            [
                $userId, (int) $state['hidden'], $state['finishedAt'], $state['accessible'],
                json_encode($state['ignored'], JSON_THROW_ON_ERROR), json_encode($state['evidence'], JSON_THROW_ON_ERROR), (int) $state['initialized'],
            ],
        );
    }

    /**
     * @param GuideState $state
     * @return GuideState
     */
    private function initialize(User $user, array $state): array
    {
        $profile = $user->getProfile();
        if ($state['initialized'] || $profile?->getId() === null) {
            return $state;
        }
        $profileId = $profile->getId();
        $row = $this->connection->fetchAssociative(
            'SELECT display_name, avatar_filename, target_weight FROM profile WHERE id = ?', [$profileId],
        );
        if ($row === false) {
            return $state;
        }

        // The old profile migration used these placeholder nicknames.
        if (!in_array(mb_strtolower(trim((string) $row['display_name'])), ['', 'jane doe', 'john doe'], true)) {
            $state['evidence'][] = 'nickname';
        }
        if ($row['avatar_filename'] !== null) {
            $state['evidence'][] = 'avatar';
        }
        if ($row['target_weight'] !== null) {
            $state['evidence'][] = 'goal';
        }
        $sources = ['motivation' => 'motivation_point', 'milestone' => 'milestone'];
        foreach (['weight' => 'weights', 'meal' => 'meals', 'drink' => 'drinks', 'sleep' => 'sleep', 'activity' => 'activities', 'checkin' => 'checkins'] as $mission => $condition) {
            $sources[$mission] = AchievementHistory::CUMULATIVE_SOURCES[$condition][0];
        }
        $queries = array_map(static fn (string $table): string => "EXISTS (SELECT 1 FROM $table WHERE profile_id = ?)", $sources);
        $presence = $this->connection->fetchNumeric('SELECT '.implode(', ', $queries), array_fill(0, count($sources), $profileId));
        foreach (array_keys($sources) as $index => $mission) {
            if ((bool) ($presence[$index] ?? false)) {
                $state['evidence'][] = $mission;
            }
        }

        $state['evidence'] = array_values(array_unique($state['evidence']));
        $state['initialized'] = true;
        $this->store((int) $user->getId(), $state);

        return $state;
    }

    /**
     * @param GuideState $state
     * @return array<string, mixed>
     */
    private function summarize(int $userId, array $state): array
    {
        $missionByAchievement = [];
        foreach (DiscoveryCatalog::MISSIONS as $mission => [, , , $achievement]) {
            if ($achievement !== null) {
                $missionByAchievement[$achievement] = $mission;
            }
        }
        $achievementIds = array_keys($missionByAchievement);
        $unlocks = $this->connection->fetchFirstColumn(
            'SELECT achievement_id FROM achievement_unlock WHERE user_id = ? AND achievement_id IN ('.implode(',', array_fill(0, count($achievementIds), '?')).')',
            [$userId, ...$achievementIds],
        );
        $realized = [...$state['evidence'], ...array_values(array_intersect_key($missionByAchievement, array_flip($unlocks)))];

        return DiscoveryProgress::summarize($realized, $state['ignored'], $state['accessible']);
    }

    /** @param array<string, mixed> $summary
     *  @return list<string>
     */
    private function realizedFromSummary(array $summary): array
    {
        $realized = [];
        foreach ($summary['stages'] as $stage) {
            foreach ($stage['missions'] as $mission => $details) {
                if ($details['state'] === 'realized') {
                    $realized[] = $mission;
                }
            }
        }

        return $realized;
    }
}
