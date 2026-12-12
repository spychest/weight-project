<?php

declare(strict_types=1);

namespace App\Service\Discovery;

final class DiscoveryProgress
{
    /**
     * @param list<string> $realized
     * @param list<string> $ignored
     * @return array{stages: array<int, array{title: string, accessible: bool, complete: bool, missions: array<string, array{title: string, route: string, state: string}>}>, realized: int, ignored: int, treated: int, total: int, current: ?int, accessible: int, completedStages: int}
     */
    public static function summarize(array $realized, array $ignored, int $previouslyAccessible): array
    {
        $stages = [];
        $realizedCount = $ignoredCount = $completedStages = 0;
        $current = null;
        $accessible = $previouslyAccessible;
        foreach (DiscoveryCatalog::STAGES as $number => $title) {
            $missions = [];
            $complete = true;
            foreach (DiscoveryCatalog::MISSIONS as $id => [$stage, $missionTitle, $route]) {
                if ($stage !== $number) {
                    continue;
                }
                $state = 'pending';
                if (in_array($id, $realized, true)) {
                    $state = 'realized';
                    ++$realizedCount;
                } elseif (in_array($id, $ignored, true)) {
                    $state = 'ignored';
                    ++$ignoredCount;
                } else {
                    $complete = false;
                }
                $missions[$id] = ['title' => $missionTitle, 'route' => $route, 'state' => $state];
            }
            if ($complete) {
                ++$completedStages;
            } else {
                $current ??= $number;
            }
            if ($complete && $number <= $accessible) {
                $accessible = max($accessible, min(count(DiscoveryCatalog::STAGES), $number + 1));
            }
            $stages[$number] = [
                'title' => $title, 'accessible' => $number <= $accessible, 'complete' => $complete, 'missions' => $missions,
            ];
        }

        return [
            'stages' => $stages, 'realized' => $realizedCount, 'ignored' => $ignoredCount,
            'treated' => $realizedCount + $ignoredCount, 'total' => count(DiscoveryCatalog::MISSIONS),
            'current' => $current, 'accessible' => $accessible, 'completedStages' => $completedStages,
        ];
    }
}
