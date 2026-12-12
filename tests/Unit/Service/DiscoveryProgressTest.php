<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\Discovery\DiscoveryCatalog;
use App\Service\Discovery\DiscoveryProgress;
use PHPUnit\Framework\TestCase;

final class DiscoveryProgressTest extends TestCase
{
    public function testTheGuideHasElevenMissionsAcrossFourOrderedStages(): void
    {
        self::assertCount(11, DiscoveryCatalog::MISSIONS);
        self::assertSame(['À votre image', 'Trouver sa direction', 'Les premières habitudes', 'Au-delà du poids'], array_values(DiscoveryCatalog::STAGES));
        self::assertSame([1 => 2, 2 => 3, 3 => 3, 4 => 3], array_count_values(array_column(DiscoveryCatalog::MISSIONS, 0)));
    }

    public function testEarlyActionsAndIgnoredMissionsAdvanceWithRealizedPriority(): void
    {
        $progress = DiscoveryProgress::summarize(['avatar', 'goal', 'weight'], ['avatar'], 1);
        self::assertSame(1, $progress['current']);
        self::assertSame(1, $progress['accessible']);
        self::assertSame(3, $progress['realized']);
        self::assertSame(0, $progress['ignored']);
        self::assertSame('realized', $progress['stages'][3]['missions']['weight']['state']);
        self::assertFalse($progress['stages'][3]['accessible']);

        $progress = DiscoveryProgress::summarize(['avatar', 'goal', 'weight'], ['nickname', 'motivation', 'milestone'], 1);
        self::assertSame(3, $progress['current']);
        self::assertSame(3, $progress['accessible']);
        self::assertSame(6, $progress['treated']);
        self::assertSame(3, $progress['ignored']);

        $progress = DiscoveryProgress::summarize(['avatar', 'goal', 'weight'], ['motivation', 'milestone'], 3);
        self::assertSame(1, $progress['current']);
        self::assertTrue($progress['stages'][3]['accessible']);
    }
}
