<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\Achievement\AchievementCatalog;
use App\Service\Achievement\AchievementRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AchievementRulesTest extends TestCase
{
    public function testTheCatalogHasExactlyTheAgreedCategoriesAndBadges(): void
    {
        $root = dirname(__DIR__, 3);
        $definitions = (new AchievementCatalog($root))->all();
        self::assertCount(52, $definitions);
        self::assertSame([
            'Journal personnel' => 24, 'Régularité' => 4, 'Recettes' => 5, 'Objectifs et motivations' => 3,
            'Compte et profil' => 4, 'Alimentation et courses' => 4, 'Rapports et données' => 4, 'Interface' => 4,
        ], array_count_values(array_column($definitions, 'category')));
        self::assertSame(['avatar', 'nickname', 'discord', 'dark-mode', 'reminders', 'pwa', 'discovery-completed'], array_keys(
            array_filter($definitions, static fn (array $definition): bool => $definition['hidden'] ?? false),
        ));
        self::assertCount(52, array_unique(array_column($definitions, 'illustration')));
        $hashes = [];
        foreach (array_column($definitions, 'illustration') as $illustration) {
            $svg = simplexml_load_file($root.'/public/'.$illustration);
            self::assertInstanceOf(\SimpleXMLElement::class, $svg);
            self::assertSame('0 0 64 64', (string) $svg['viewBox']);
            $hashes[] = hash_file('sha256', $root.'/public/'.$illustration);
        }
        self::assertCount(52, array_unique($hashes));
        self::assertFileExists($root.'/public/images/achievements/hidden.svg');
    }

    #[DataProvider('cumulativeFamilies')]
    public function testThresholdCatalog(string $condition, array $expected): void
    {
        $catalog = new AchievementCatalog(dirname(__DIR__, 3));
        self::assertSame($expected, array_column($catalog->forCondition($condition), 'threshold'));
    }

    public static function cumulativeFamilies(): iterable
    {
        foreach (['weights', 'meals', 'drinks', 'sleep', 'checkins', 'activities'] as $condition) {
            yield $condition => [$condition, [1, 3, 7, 15]];
        }
        yield 'recipes' => ['recipes', [1, 3, 5, 7]];
        yield 'streak' => ['streak', [2, 3, 5, 7]];
    }

    public function testStreakCombinesDatesAndExcludesGapsDuplicatesAndFutureDates(): void
    {
        $today = new \DateTimeImmutable('2026-12-12');
        $dates = ['2026-12-13', '2026-12-11', '2026-12-09', '2026-12-11', '2026-12-12'];
        self::assertSame(2, AchievementRules::bestStreak($dates, $today));
        $dates[] = '2026-12-10';
        self::assertSame(4, AchievementRules::bestStreak($dates, $today));
        self::assertSame('2026-12-11', AchievementRules::streakThresholdDays($dates, $today)[3]);
    }

    public function testGoalDirectionAndEquality(): void
    {
        self::assertTrue(AchievementRules::reachedGoal(90, 75, 74));
        self::assertTrue(AchievementRules::reachedGoal(60, 75, 76));
        self::assertTrue(AchievementRules::reachedGoal(75, 75, 75));
        self::assertFalse(AchievementRules::reachedGoal(90, 75, 76));
        self::assertFalse(AchievementRules::reachedGoal(60, 75, 74));
        self::assertFalse(AchievementRules::reachedGoal(75, 75, 74));
        self::assertFalse(AchievementRules::reachedGoal(null, 75, 75));
    }
}
