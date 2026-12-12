<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Milestone;
use App\Entity\Profile;
use App\Entity\User;
use App\Kernel;
use App\Service\Achievement\AchievementService;
use App\Service\Discovery\DiscoveryCatalog;
use App\Service\Discovery\DiscoveryGuide;
use App\Service\ProfileDataBackupService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class DiscoveryGuideTest extends WebTestCase
{
    protected static function createKernel(array $options = []): Kernel
    {
        return new Kernel('test', true);
    }

    public function testThePagesAndExistingMilestoneFormFollowGuideProgress(): void
    {
        $this->requireDedicatedDatabase();
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setEmail('guide-web-'.bin2hex(random_bytes(6)).'@example.test');
        $profile = (new Profile())->setUser($user)->setHeight(170)->setBirthDate(new \DateTimeImmutable('1990-01-01'))
            ->setBiologicalGender('male')->setDisplayName('Camille')->setStartingWeight(76)->setTargetWeight(80);
        $manager->persist($user);
        $manager->persist($profile);
        $manager->flush();
        $userId = (int) $user->getId();
        $client->loginUser($user);

        try {
            $client->request('GET', '/dashboard');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('#discovery-dashboard-title');
            self::assertSelectorCount(2, '.discovery-mission');
            $crawler = $client->request('GET', '/mes-premiers-pas');
            self::assertSelectorCount(4, '.discovery-stage');
            self::assertSelectorExists('[data-mission="nickname"][data-state="realized"]');
            self::assertSelectorNotExists('[data-mission="milestone"]');
            $client->request('POST', '/mes-premiers-pas/mission/avatar/ignore');
            self::assertResponseStatusCodeSame(403);
            $client->submit($crawler->filter('[data-mission="avatar"] form')->form());
            self::assertResponseRedirects('/mes-premiers-pas');
            $crawler = $client->followRedirect();
            self::assertSelectorExists('[data-mission="goal"][data-state="realized"]');
            self::assertSelectorExists('[data-mission="milestone"] a[data-modal-form]');
            $client->submit($crawler->filter('[data-mission="avatar"] form')->form());
            $client->followRedirect();
            self::assertSelectorExists('[data-mission="avatar"][data-state="pending"]');
            self::assertSelectorExists('[data-mission="milestone"]');

            $crawler = $client->request('GET', '/milestone/new');
            $form = $crawler->filter('.form-card form')->form([
                'milestone[title]' => 'Jalon de test', 'milestone[type]' => 'Poids', 'milestone[targetValue]' => '78',
            ]);
            $client->submit($form);
            self::assertResponseRedirects('/dashboard');
            $crawler = $client->request('GET', '/mes-premiers-pas');
            self::assertSelectorExists('[data-mission="milestone"][data-state="realized"]');
            $client->submit($crawler->filter('form[action$="/visibilite/hide"]')->form());
            $client->request('GET', '/dashboard');
            self::assertSelectorNotExists('#discovery-dashboard-title');
            $crawler = $client->request('GET', '/account');
            $client->submit($crawler->filter('#discovery-settings form')->form());
            $client->request('GET', '/dashboard');
            self::assertSelectorExists('#discovery-dashboard-title');
        } finally {
            $manager->getConnection()->delete('app_user', ['id' => $userId]);
        }
    }

    #[DataProvider('modes')]
    public function testCompletionAndBackupArePrivatePersistentAndIndependentOfGamification(string $mode): void
    {
        $this->requireDedicatedDatabase();
        self::bootKernel();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $guide = $container->get(DiscoveryGuide::class);
        $achievement = $container->get(AchievementService::class);
        $backup = $container->get(ProfileDataBackupService::class);
        $connection = $manager->getConnection();
        $connection->beginTransaction();
        try {
            $user = (new User())->setEmail('guide-'.bin2hex(random_bytes(6)).'@example.test');
            $user->setAchievementMode($mode);
            $profile = (new Profile())->setUser($user)->setHeight(170)->setBirthDate(new \DateTimeImmutable('1990-01-01'))
                ->setBiologicalGender('male')->setDisplayName('John Doe');
            $manager->persist($user);
            $manager->persist($profile);
            $manager->flush();
            $userId = (int) $user->getId();
            self::assertSame(0, $guide->view($user)['treated']);
            try {
                $guide->finish($user);
                self::fail('Le guide doit encore être ouvert.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                self::assertNull($guide->view($user)['finishedAt']);
            }
            $guide->changeVisibility($user, true);
            foreach (DiscoveryCatalog::MISSIONS as $mission => [, , , $unlock]) {
                $guide->changeMission($user, $mission, true);
                if ($mode === 'hidden') {
                    continue;
                }
                if ($mission === 'milestone') {
                    $milestone = (new Milestone())->setProfile($profile)->setTitle('Jalon')->setType('POIDS')->setTargetValue(70);
                    $manager->persist($milestone);
                    $guide->saveNewMilestone($user);
                    $manager->remove($milestone);
                    $manager->flush();
                } elseif ($unlock !== null && $mission !== 'sleep') {
                    $achievement->insertUnlock($userId, $unlock, '2026-01-01 10:00:00');
                }
            }
            self::assertNull($guide->view($user, dashboard: true));
            self::assertSame($mode === 'hidden' ? 0 : 10, $guide->view($user)['realized']);
            self::assertSame($mode === 'hidden' ? 11 : 1, $guide->view($user)['ignored']);
            self::assertNull($guide->view($user)['finishedAt']);
            $guide->finish($user);
            $guide->finish($user);
            self::assertSame(1, (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM achievement_unlock WHERE user_id = ? AND achievement_id = ? AND pending_toast = ?',
                [$userId, DiscoveryCatalog::FINAL_ACHIEVEMENT, (int) ($mode === 'enabled')],
            ));

            $guide->changeMission($user, 'sleep', false);
            self::assertNotNull($guide->view($user)['finishedAt']);
            self::assertSame(4, $guide->view($user)['accessible']);
            $document = $backup->exportProfile($profile);
            $modifiedDocument = $document;
            $modifiedDocument['discoveryGuide']['accessible'] = 1;
            try {
                $backup->importProfile($profile, json_encode($modifiedDocument, JSON_THROW_ON_ERROR));
                self::fail('Une section modifiée doit être refusée.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('Mes premiers pas', $exception->getMessage());
            }
            $connection->delete('discovery_guide', ['user_id' => $userId]);
            $connection->delete('achievement_unlock', ['user_id' => $userId, 'achievement_id' => DiscoveryCatalog::FINAL_ACHIEVEMENT]);
            $backup->importProfile($profile, json_encode($document, JSON_THROW_ON_ERROR));
            self::assertSame($document['discoveryGuide']['finishedAt'], $guide->view($user)['finishedAt']);
            self::assertSame('pending', $guide->view($user)['stages'][4]['missions']['sleep']['state']);
            self::assertSame(0, (int) $connection->fetchOne(
                'SELECT pending_toast FROM achievement_unlock WHERE user_id = ? AND achievement_id = ?',
                [$userId, DiscoveryCatalog::FINAL_ACHIEVEMENT],
            ));
            $manager->remove($user);
            $manager->flush();
            self::assertFalse($connection->fetchOne('SELECT user_id FROM discovery_guide WHERE user_id = ?', [$userId]));
        } finally {
            $connection->rollBack();
        }
    }

    public static function modes(): iterable
    {
        foreach (['enabled', 'silent', 'hidden'] as $mode) {
            yield $mode => [$mode];
        }
    }

    private function requireDedicatedDatabase(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_achievements_v1') {
            self::markTestSkipped('Ce test nécessite la base MariaDB dédiée aux succès.');
        }
    }
}
