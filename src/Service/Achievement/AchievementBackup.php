<?php

declare(strict_types=1);

namespace App\Service\Achievement;

use App\Entity\User;
use App\Service\Discovery\DiscoveryCatalog;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class AchievementBackup
{
    public function __construct(
        private readonly Connection $connection,
        private readonly AchievementService $achievements,
        private readonly AchievementCatalog $catalog,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function export(User $user): ?array
    {
        if ($user->getId() === null) {
            return null;
        }

        $snapshot = [
            'mode' => $user->getAchievementMode(),
            'progress' => $this->connection->fetchAllKeyValue(
                "SELECT condition_key, progress_count FROM achievement_progress WHERE user_id = ? AND condition_key <> 'initialized' ORDER BY condition_key", [$user->getId()],
            ),
            'unlocks' => $this->connection->fetchAllKeyValue(
                'SELECT achievement_id, unlocked_at FROM achievement_unlock WHERE user_id = ? ORDER BY achievement_id', [$user->getId()],
            ),
        ];
        $snapshot['signature'] = $this->signature($snapshot, $user->getId());

        return $snapshot;
    }

    /** @return array{mode: string, progress: array<string, int>, unlocks: array<string, string>}|null */
    public function validate(mixed $data, ?int $userId): ?array
    {
        if ($data === null) {
            return null;
        }
        if ($userId === null || !is_array($data) || !is_string($data['signature'] ?? null)) {
            throw new \InvalidArgumentException('La section des succès est invalide.');
        }
        $signature = $data['signature'];
        unset($data['signature']);
        if (!hash_equals($this->signature($data, $userId), $signature)
            || !in_array($data['mode'] ?? null, ['enabled', 'silent', 'hidden'], true)
            || !is_array($data['progress'] ?? null) || !is_array($data['unlocks'] ?? null)) {
            throw new \InvalidArgumentException('La section des succès ne correspond pas à ce compte ou a été modifiée.');
        }

        $progress = $unlocks = [];
        foreach ($data['progress'] as $condition => $count) {
            if (($condition !== 'streak' && !isset(AchievementHistory::CUMULATIVE_SOURCES[$condition]))
                || filter_var($count, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]) === false) {
                throw new \InvalidArgumentException('Compteur de succès invalide.');
            }
            $progress[$condition] = (int) $count;
        }
        foreach ($data['unlocks'] as $id => $date) {
            $parsedDate = is_string($date) && !str_contains($date, "\0")
                ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date)
                : false;
            if (!isset($this->catalog->all()[$id]) || $parsedDate === false || $parsedDate->format('Y-m-d H:i:s') !== $date) {
                throw new \InvalidArgumentException('Déblocage de succès invalide.');
            }
            $unlocks[$id] = $date;
        }

        return ['mode' => $data['mode'], 'progress' => $progress, 'unlocks' => $unlocks];
    }

    /** @param array{mode: string, progress: array<string, int>, unlocks: array<string, string>} $snapshot */
    public function restore(User $user, array $snapshot): void
    {
        $userId = $user->getId() ?? throw new \LogicException('Un compte enregistré est requis.');
        $this->achievements->changeMode($user, $snapshot['mode']);
        foreach ($snapshot['progress'] as $condition => $count) {
            $this->achievements->keepProgress($userId, $condition, $count);
        }
        foreach ($snapshot['unlocks'] as $id => $date) {
            if ($id === DiscoveryCatalog::FINAL_ACHIEVEMENT) {
                // The signed guide snapshot is authoritative for explicit completion.
                continue;
            }
            $this->achievements->insertUnlock($userId, $id, $date);
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function signature(array $snapshot, int $userId): string
    {
        return hash_hmac('sha256', "weight-project-achievements:$userId\n".json_encode($snapshot, JSON_THROW_ON_ERROR), $this->secret);
    }
}
