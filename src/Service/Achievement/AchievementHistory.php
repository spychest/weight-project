<?php

declare(strict_types=1);

namespace App\Service\Achievement;

use App\Entity\Profile;
use Doctrine\DBAL\Connection;

final class AchievementHistory
{
    public const CUMULATIVE_SOURCES = [
        'weights' => ['weight_entry', 'measured_at'],
        'meals' => ['food_event', 'eaten_at'],
        'drinks' => ['drink_entry', 'date'],
        'sleep' => ['sleep_entry', 'date'],
        'checkins' => ['daily_checkin', 'date'],
        'activities' => ['activity', 'date'],
        'recipes' => ['recipe', null],
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return list<string> */
    public function journalDays(int $profileId, \DateTimeImmutable $today, ?\DateTimeImmutable $around = null): array
    {
        $queries = $parameters = [];
        $start = $around?->modify('-6 days')->format('Y-m-d');
        $end = min($today->format('Y-m-d'), $around?->modify('+6 days')->format('Y-m-d') ?? $today->format('Y-m-d'));
        foreach (self::CUMULATIVE_SOURCES as [$table, $dateColumn]) {
            if ($dateColumn === null) {
                continue;
            }

            $query = "SELECT DISTINCT DATE($dateColumn) AS business_day FROM $table WHERE profile_id = ? AND $dateColumn < ?";
            array_push($parameters, $profileId, (new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d'));
            if ($start !== null) {
                $query .= " AND $dateColumn >= ?";
                $parameters[] = $start;
            }
            $queries[] = $query;
        }

        /** @var list<string> $businessDays */
        $businessDays = $this->connection->fetchFirstColumn(implode(' UNION ', $queries), $parameters);

        return $businessDays;
    }

    public function firstReachedGoal(Profile $profile, \DateTimeImmutable $today): ?string
    {
        $startingWeight = $profile->getStartingWeight();
        $targetWeight = $profile->getTargetWeight();
        if ($startingWeight === null || $targetWeight === null) {
            return null;
        }

        $comparison = match ($startingWeight <=> $targetWeight) {
            1 => '<=',
            -1 => '>=',
            default => '=',
        };
        $date = $this->connection->fetchOne(
            "SELECT MIN(measured_at) FROM weight_entry WHERE profile_id = ? AND weight $comparison ? AND measured_at < ?",
            [$profile->getId(), $targetWeight, $today->modify('+1 day')->format('Y-m-d')],
        );

        return is_string($date) ? $date : null;
    }
}
