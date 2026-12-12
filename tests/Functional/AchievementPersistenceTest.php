<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Profile;
use App\Entity\Activity;
use App\Entity\FoodEvent;
use App\Entity\User;
use App\Entity\WeightEntry;
use App\Enum\MealType;
use App\Kernel;
use App\Service\Achievement\AchievementBackfill;
use App\Service\Achievement\AchievementBackup;
use App\Service\Achievement\AchievementService;
use App\Service\Achievement\AchievementView;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AchievementPersistenceTest extends KernelTestCase
{
    protected static function createKernel(array $options = []): Kernel
    {
        return new Kernel('test', true);
    }

    public function testTheEngineAwardsEveryCumulativeThresholdAtTheRightCount(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_achievements_v1') {
            self::markTestSkipped('Ce test nécessite la base MariaDB dédiée au lot succès.');
        }

        self::bootKernel();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $manager = $container->get(EntityManagerInterface::class);
        $service = $container->get(AchievementService::class);
        $connection->beginTransaction();
        try {
            $user = (new User())->setEmail('thresholds-'.bin2hex(random_bytes(6)).'@example.test');
            $manager->persist($user);
            $manager->flush();
            $userId = (int) $user->getId();
            foreach (['weights', 'meals', 'drinks', 'sleep', 'checkins', 'activities', 'recipes'] as $condition) {
                $thresholds = $condition === 'recipes' ? [1, 3, 5, 7] : [1, 3, 7, 15];
                for ($count = 1; $count <= max($thresholds); ++$count) {
                    $service->save($user, [], $condition, static fn (): int => $count);
                    $service->save($user, [], $condition, static fn (): int => $count);
                    $unlocked = $connection->fetchFirstColumn(
                        'SELECT achievement_id FROM achievement_unlock WHERE user_id = ? AND achievement_id LIKE ?',
                        [$userId, $condition.'-%'],
                    );
                    self::assertSame($count, $service->progress($userId, $condition));
                    self::assertEqualsCanonicalizing(array_values(array_map(
                        static fn (int $threshold): string => $condition.'-'.$threshold,
                        array_filter($thresholds, static fn (int $threshold): bool => $threshold <= $count),
                    )), $unlocked);
                }
            }
        } finally {
            $connection->rollBack();
        }
    }

    public function testTheJournalBackfillAndPreferencesArePrivateAndPersistent(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_achievements_v1') {
            self::markTestSkipped('Ce test nécessite la base MariaDB dédiée au lot succès.');
        }

        self::bootKernel();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $entityManager = $container->get(EntityManagerInterface::class);
        $service = $container->get(AchievementService::class);
        $backfill = $container->get(AchievementBackfill::class);
        $backup = $container->get(AchievementBackup::class);
        $view = $container->get(AchievementView::class);
        $connection->beginTransaction();

        try {
            $user = (new User())->setEmail('achievements-'.bin2hex(random_bytes(6)).'@example.test');
            $other = (new User())->setEmail('other-'.bin2hex(random_bytes(6)).'@example.test')->setRoles(['ROLE_ADMIN']);
            $profile = (new Profile())->setUser($user)->setHeight(170)->setBirthDate(new \DateTimeImmutable('1990-01-01'))
                ->setBiologicalGender('other')->setDisplayName('Test')->setStartingWeight(90)->setTargetWeight(75);
            foreach ([$user, $other, $profile] as $entity) {
                $entityManager->persist($entity);
            }
            $entityManager->flush();
            $userId = $user->getId();
            self::assertNotNull($userId);
            $today = new \DateTimeImmutable('today');
            $lastEntry = null;
            foreach ([0, -2, -1] as $index => $dayOffset) {
                $day = $today->modify(sprintf('%+d days', $dayOffset));
                $entry = (new WeightEntry())->setProfile($profile)->setMeasuredAt($day)->setWeight($index === 2 ? 74 : 80);
                $entityManager->persist($entry);
                $service->save($user, [], 'weights', $entry->getId(...), $day, $entry->getWeight(), str_pad((string) $index, 32, '0'));
                $lastEntry = $entry;
            }
            self::assertNotNull($lastEntry);
            $service->save($user, [], 'weights', $lastEntry->getId(...), $lastEntry->getMeasuredAt());
            self::assertSame(3, $service->progress($userId, 'weights'));
            self::assertSame(3, $service->progress($userId, 'streak'));
            $unlocks = $backup->export($user)['unlocks'];
            self::assertArrayHasKey('goal-reached', $unlocks);
            self::assertArrayHasKey('weights-3', $unlocks);
            self::assertArrayNotHasKey('weights-7', $unlocks);
            self::assertSame(0, $view->page($other, '')['unlocked']);
            $locked = array_merge(...array_values($view->page($user, 'locked')['categories']));
            self::assertCount(6, array_filter($locked, static fn (array $achievement): bool => $achievement['title'] === 'Succès caché'));
            self::assertNotContains("Discor'Dishes", array_column($locked, 'title'));
            self::assertCount(5, array_merge(...array_values($view->page($user, 'unlocked')['categories'])));
            self::assertCount(5, $view->consumeToasts($user));
            self::assertSame([], $view->consumeToasts($user));

            $mealDate = $today->modify('-3 days');
            $meal = (new FoodEvent())->setProfile($profile)->setEatenAt($mealDate)
                ->setMealType(MealType::cases()[0])->setDescription('Repas de test');
            $entityManager->persist($meal);
            $service->save($user, [], 'meals', $meal->getId(...), $mealDate);
            self::assertSame(4, $service->progress($userId, 'streak'));
            $futureDate = $today->modify('+1 day');
            $futureActivity = (new Activity())->setProfile($profile)->setDate($futureDate)->setDescription('Activité de test');
            $entityManager->persist($futureActivity);
            $service->save($user, [], 'activities', $futureActivity->getId(...), $futureDate);
            self::assertSame(4, $service->progress($userId, 'streak'));
            self::assertCount(2, $view->consumeToasts($user));

            $entityManager->remove($lastEntry);
            $entityManager->flush();
            $backfill->initialize($user);
            $backfill->initialize($user);
            self::assertSame(3, $service->progress($userId, 'weights'));
            self::assertSame([], $view->consumeToasts($user));

            $service->changeMode($user, 'silent');
            $service->browserOrExportAction($user, 'discord');
            self::assertSame([], $view->consumeToasts($user));
            self::assertArrayHasKey('discord', $backup->export($user)['unlocks']);
            $service->changeMode($user, 'hidden');
            self::assertSame([], $view->recent($user));
            $snapshot = $backup->validate($backup->export($user), $userId);
            self::assertNotNull($snapshot);
            $backup->restore($user, $snapshot);
            $backup->restore($user, $snapshot);
            self::assertSame(3, $service->progress($userId, 'weights'));
            $tamperedSnapshot = $backup->export($user);
            $tamperedSnapshot['progress']['weights'] = 999;
            try {
                $backup->validate($tamperedSnapshot, $userId);
                self::fail('Un compteur modifié ne doit pas être restauré.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('modifiée', $exception->getMessage());
            }

            $entityManager->remove($user);
            $entityManager->flush();
            self::assertSame(0, $service->progress($userId, 'weights'));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM achievement_unlock WHERE user_id = ?', [$userId]));

            $entityManager->clear();
            $legacyUser = (new User())->setEmail('legacy-'.bin2hex(random_bytes(6)).'@example.test');
            $entityManager->persist($legacyUser);
            $legacyProfile = (new Profile())->setUser($legacyUser)->setHeight(170)->setBirthDate(new \DateTimeImmutable('1990-01-01'))
                ->setBiologicalGender('other')->setDisplayName('Historique')->setStartingWeight(60)->setTargetWeight(65);
            $entityManager->persist($legacyProfile);
            for ($offset = 0; $offset < 3; ++$offset) {
                $entityManager->persist((new WeightEntry())->setProfile($legacyProfile)->setMeasuredAt($today->modify("-$offset days"))->setWeight(66));
            }
            $entityManager->flush();
            $backfill->initialize($legacyUser);
            $backfill->initialize($legacyUser);
            self::assertSame(3, $service->progress((int) $legacyUser->getId(), 'weights'));
            self::assertArrayHasKey('goal-reached', $backup->export($legacyUser)['unlocks']);
            self::assertArrayHasKey('streak-3', $backup->export($legacyUser)['unlocks']);
            self::assertSame([], $view->consumeToasts($legacyUser));
        } finally {
            $connection->rollBack();
        }
    }
}
