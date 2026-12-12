<?php

declare(strict_types=1);

namespace App\Service\Achievement;

final class AchievementRules
{
    public static function reachedGoal(?float $startingWeight, ?float $targetWeight, float $measuredWeight): bool
    {
        if ($startingWeight === null || $targetWeight === null) {
            return false;
        }

        return match ($startingWeight <=> $targetWeight) {
            1 => $measuredWeight <= $targetWeight,
            -1 => $measuredWeight >= $targetWeight,
            default => $measuredWeight === $targetWeight,
        };
    }

    /** @param list<string> $businessDays Dates au format Y-m-d */
    public static function bestStreak(array $businessDays, \DateTimeImmutable $today): int
    {
        $milestones = self::streakThresholdDays($businessDays, $today);

        return $milestones === [] ? 0 : max(array_keys($milestones));
    }

    /**
     * @param list<string> $businessDays
     * @return array<int, string>
     */
    public static function streakThresholdDays(array $businessDays, \DateTimeImmutable $today): array
    {
        sort($businessDays);
        $lastDay = null;
        $thresholdDays = [];
        $current = 0;
        $lastEligibleDay = $today->format('Y-m-d');

        foreach (array_unique($businessDays) as $businessDay) {
            if ($businessDay > $lastEligibleDay) {
                break;
            }

            $current = $lastDay?->modify('+1 day')->format('Y-m-d') === $businessDay ? $current + 1 : 1;
            $thresholdDays[$current] ??= $businessDay;
            if ($current === 7) {
                break;
            }
            $lastDay = new \DateTimeImmutable($businessDay);
        }

        return $thresholdDays;
    }
}
