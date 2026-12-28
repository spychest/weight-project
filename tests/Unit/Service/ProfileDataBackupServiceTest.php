<?php

namespace App\Tests\Unit\Service;

use App\Entity\Profile;
use App\Entity\MotivationPoint;
use App\Entity\WeightEntry;
use App\Service\ProfileDataBackupService;
use App\Service\Achievement\AchievementBackup;
use App\Service\Achievement\AchievementBackfill;
use App\Service\Achievement\AchievementCatalog;
use App\Service\Achievement\AchievementHistory;
use App\Service\Achievement\AchievementService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProfileDataBackupServiceTest extends TestCase
{
    #[Test]
    public function itExportsAndRestoresACompleteCompatibleBackup(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $operation) => $operation());
        $entityManager->expects(self::exactly(2))->method('persist');

        $sourceProfile = (new Profile())
            ->setDisplayName('Camille')
            ->setHeight(178.0)
            ->setBirthDate(new \DateTimeImmutable('1990-04-12'))
            ->setBiologicalGender('homme')
            ->setStartingWeight(105.5)
            ->setTargetWeight(82.0);
        $sourceProfile->addWeightEntry(
            (new WeightEntry())->setWeight(99.4)->setMeasuredAt(new \DateTimeImmutable('2026-08-30 08:00:00'))->setNote('Sauvegarde'),
        );
        $sourceProfile->addMotivationPoint(
            (new MotivationPoint())->setContent('Me sentir plus libre')->setPosition(1),
        );

        $backupService = $this->backupService($entityManager);
        $backupJson = json_encode($backupService->exportProfile($sourceProfile), JSON_THROW_ON_ERROR);

        $targetProfile = (new Profile())->setHeight(160)->setBirthDate(new \DateTimeImmutable('2000-01-01'))->setBiologicalGender('autre');
        $importedEntryCount = $backupService->importProfile($targetProfile, $backupJson);

        self::assertSame(2, $importedEntryCount);
        self::assertSame('Camille', $targetProfile->getDisplayName());
        self::assertSame(178.0, $targetProfile->getHeight());
        self::assertSame('1990-04-12', $targetProfile->getBirthDate()->format('Y-m-d'));
        self::assertSame(105.5, $targetProfile->getStartingWeight());
        self::assertSame(82.0, $targetProfile->getTargetWeight());
    }

    #[Test]
    public function itRejectsAnInvalidDocumentBeforeTouchingTheDatabase(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('wrapInTransaction');
        $backupService = $this->backupService($entityManager);

        $this->expectException(\InvalidArgumentException::class);
        $backupService->importProfile(new Profile(), '{invalid json');
    }

    private function backupService(EntityManagerInterface $entityManager): ProfileDataBackupService
    {
        $connection = $this->createStub(Connection::class);
        $catalog = new AchievementCatalog(dirname(__DIR__, 3));
        $history = new AchievementHistory($connection);
        $community = (new \ReflectionClass(\App\Service\Community\CommunityPublicationService::class))->newInstanceWithoutConstructor();
        $achievements = new AchievementService($connection, $entityManager, $catalog, $history, $community, new \App\Service\Community\CommunityAccessPolicy($connection));

        $guide = new \App\Service\Discovery\DiscoveryGuide($connection, $entityManager, $achievements);

        return new ProfileDataBackupService(
            $entityManager,
            new AchievementBackup($connection, $achievements, $catalog, 'test-secret'),
            new AchievementBackfill($connection, $achievements, $catalog, $history),
            $achievements,
            new \App\Service\Discovery\DiscoveryBackup($guide, 'test-secret'),
            $guide,
            (new \ReflectionClass(\App\Service\Milestone\WeightGoalTracker::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(\App\Service\Community\CommunityBackup::class))->newInstanceWithoutConstructor(),
        );
    }
}
