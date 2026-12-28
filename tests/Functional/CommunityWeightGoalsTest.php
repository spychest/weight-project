<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Community\CommunityPreference;
use App\Entity\Milestone;
use App\Entity\Profile;
use App\Entity\User;
use App\Kernel;
use App\Service\ProfileDataBackupService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CommunityWeightGoalsTest extends WebTestCase
{
    protected static function createKernel(array $options = []): Kernel
    {
        return new Kernel('test', true);
    }

    public function testEditingFinalGoalKeepsPendingIdentityAndCreatesAnotherAfterAchievement(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $owner = (new User())->setEmail('community-final-goal-'.bin2hex(random_bytes(6)).'@example.test');
        $owner->getCommunityPreferences()->set(CommunityPreference::AutoShareFinalGoals, true);
        $profile = (new Profile())->setUser($owner)->setDisplayName('Camille')->setHeight(173)->setBiologicalGender('female')
            ->setBirthDate(new \DateTimeImmutable('2000-01-03'))->setStartingWeight(100)->setTargetWeight(80);
        $manager->persist($owner);
        $manager->persist($profile);
        $manager->flush();
        $ownerId = $owner->getId();
        $client->loginUser($owner);
        $editTarget = static function (int $target) use ($client): void {
            $crawler = $client->request('GET', '/profile/edit');
            $form = $crawler->filter('form[name="profile"]')->form(['profile[targetWeight]' => (string) $target]);
            $client->submit($form);
            self::assertResponseRedirects('/dashboard');
        };
        $currentGoal = static fn (): mixed => $connection->fetchOne(
            'SELECT id FROM weight_goal_history WHERE owner_id = ? AND intermediate = FALSE AND is_current = TRUE', [$ownerId],
        );
        $reachGoal = static function () use ($client, $connection, $ownerId): void {
            $connection->update('weight_goal_history', ['eligible_from' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')], ['owner_id' => $ownerId, 'is_current' => 1]);
            $crawler = $client->request('GET', '/weight/new');
            $form = $crawler->filter('form[name="weight_entry"]')->form([
                'weight_entry[weight]' => '71', 'weight_entry[measuredAt]' => (new \DateTimeImmutable('-2 minutes'))->format('Y-m-d\TH:i'),
            ]);
            $client->submit($form);
            self::assertResponseRedirects('/dashboard');
        };
        try {
            $editTarget(78);
            $original = $currentGoal();
            self::assertIsString($original);
            $editTarget(76);
            self::assertSame($original, $currentGoal());
            $reachGoal();
            self::assertSame($original, $connection->fetchOne('SELECT source_key FROM community_publication WHERE author_id = ?', [$ownerId]));
            $editTarget(72);
            self::assertNotSame($original, $currentGoal());
            self::assertNotFalse($connection->fetchOne('SELECT achieved_at FROM weight_goal_history WHERE id = ?', [$original]));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM community_publication WHERE author_id = ?', [$ownerId]));
        } finally {
            $connection->delete('app_user', ['id' => $ownerId]);
        }
    }

    public function testMeasurementsRevalidateHistoryAndPreserveVoluntaryWithdrawal(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $owner = (new User())->setEmail('community-goals-'.bin2hex(random_bytes(6)).'@example.test');
        $owner->getCommunityPreferences()->set(CommunityPreference::AutoShareMilestones, true);
        $profile = (new Profile())->setUser($owner)->setDisplayName('Camille')->setHeight(173)->setBiologicalGender('female')
            ->setBirthDate(new \DateTimeImmutable('2000-01-03'))->setStartingWeight(100)->setTargetWeight(80);
        $milestone = (new Milestone())->setProfile($profile)->setTitle('Titre privé 90 kg')->setTargetValue(90)->setType('Poids');
        foreach ([$owner, $profile, $milestone] as $entity) {
            $manager->persist($entity);
        }
        $manager->flush();
        $ownerId = $owner->getId();
        $profileId = $profile->getId();
        $client->loginUser($owner);
        $measurementDate = (new \DateTimeImmutable('-2 minutes'))->format('Y-m-d\TH:i');
        $saveMeasurement = static function (string $url, int $weight) use ($client, $measurementDate): void {
            $crawler = $client->request('GET', $url);
            $form = $crawler->filter('form[name="weight_entry"]')->form();
            $form['weight_entry[weight]'] = (string) $weight;
            $form['weight_entry[measuredAt]'] = $measurementDate;
            $client->submit($form);
            self::assertResponseRedirects('/dashboard');
        };
        $findMeasurements = static fn (): array => $connection->fetchFirstColumn('SELECT id FROM weight_entry WHERE profile_id = ? ORDER BY id', [$profileId]);
        $findShare = static fn (string $type): mixed => $connection->fetchOne(
            'SELECT id FROM community_publication WHERE author_id = ? AND type = ?', [$ownerId, $type],
        );

        try {
            $saveMeasurement('/weight/new', 88);
            $milestonePublication = $findShare('milestone');
            self::assertNotFalse($milestonePublication);
            self::assertFalse($findShare('final_goal'));
            [$first] = $findMeasurements();
            $saveMeasurement('/weight/new', 96);
            self::assertSame($milestonePublication, $findShare('milestone'));
            $saveMeasurement('/weight/new', 86);
            [, , $otherEvidence] = $findMeasurements();
            $saveMeasurement('/weight/new/'.$first, 95);
            self::assertSame($milestonePublication, $findShare('milestone'));

            $crawler = $client->request('GET', '/weight/show/'.$otherEvidence);
            $client->submit($crawler->filter('form[action="/weight/'.$otherEvidence.'/delete"]')->form());
            self::assertResponseRedirects('/weight');
            self::assertFalse($findShare('milestone'));
            $milestoneKey = $connection->fetchOne('SELECT id FROM weight_goal_history WHERE owner_id = ? AND intermediate = TRUE', [$ownerId]);
            self::assertIsString($milestoneKey);

            $connection->update('weight_goal_history', ['eligible_from' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')], ['owner_id' => $ownerId, 'intermediate' => 0]);
            $saveMeasurement('/weight/new', 79);
            self::assertNotFalse($findShare('milestone'));
            self::assertFalse($findShare('final_goal'));
            self::assertSame($milestoneKey, $connection->fetchOne('SELECT id FROM weight_goal_history WHERE owner_id = ? AND intermediate = TRUE', [$ownerId]));
            $client->request('GET', '/weight/goals');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', 'Objectif final');
            $finalKey = $connection->fetchOne('SELECT id FROM weight_goal_history WHERE owner_id = ? AND intermediate = FALSE', [$ownerId]);
            $crawler = $client->request('GET', '/community/publications/source/final_goal/'.$finalKey.'?format=html');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', 'Partage d’un accomplissement');
            self::assertSelectorTextNotContains('main', '80 kg');
            $client->submit($crawler->selectButton('Confirmer le partage')->form());
            self::assertResponseStatusCodeSame(303);
            $crawler = $client->followRedirect();
            self::assertSelectorCount(1, 'main time');
            self::assertSame($connection->fetchOne(
                "SELECT published_at FROM community_publication WHERE author_id = ? AND type = 'final_goal'", [$ownerId],
            ), (new \DateTimeImmutable($crawler->filter('main time')->attr('datetime')))->format('Y-m-d H:i:s'));
            $client->submit($crawler->selectButton('Confirmer le retrait')->form());
            self::assertResponseRedirects('/weight/goals', 303);
            $rows = $findMeasurements();
            $saveMeasurement('/weight/new/'.end($rows), 95);
            $saveMeasurement('/weight/new', 79);
            self::assertSame('withdrawn', $connection->fetchOne(
                'SELECT state FROM community_publication WHERE author_id = ? AND type = ?', [$ownerId, 'final_goal'],
            ));
            $manager->clear();
            $restoredProfile = $manager->find(Profile::class, $profileId);
            self::assertInstanceOf(Profile::class, $restoredProfile);
            $backup = self::getContainer()->get(ProfileDataBackupService::class);
            $document = $backup->exportProfile($restoredProfile);
            self::assertCount(7, $document['community']['preferences']);
            self::assertArrayHasKey($milestoneKey, $document['community']['goals']);
            self::assertArrayHasKey($finalKey, $document['community']['goals']);
            $connection->update('app_user', ['community_auto_share_final_goals' => 0, 'community_suspension_permanent' => 1], ['id' => $ownerId]);
            $sharesBeforeRestore = $connection->fetchAllAssociative('SELECT id, source_key, state FROM community_publication WHERE author_id = ? ORDER BY id', [$ownerId]);
            $tampered = $document;
            $tampered['community']['preferences']['enabled'] = false;
            try {
                $backup->importProfile($restoredProfile, json_encode($tampered, JSON_THROW_ON_ERROR));
                self::fail('Les préférences modifiées doivent invalider la signature.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('modifiée', $exception->getMessage());
            }
            $backup->importProfile($restoredProfile, json_encode($document, JSON_THROW_ON_ERROR));
            self::assertSame((int) $document['community']['preferences']['autoShareFinalGoals'], (int) $connection->fetchOne('SELECT community_auto_share_final_goals FROM app_user WHERE id = ?', [$ownerId]));
            self::assertSame(1, (int) $connection->fetchOne('SELECT community_suspension_permanent FROM app_user WHERE id = ?', [$ownerId]));
            self::assertSame($finalKey, $connection->fetchOne('SELECT id FROM weight_goal_history WHERE owner_id = ? AND intermediate = FALSE AND is_current = TRUE', [$ownerId]));
            self::assertSame($sharesBeforeRestore, $connection->fetchAllAssociative('SELECT id, source_key, state FROM community_publication WHERE author_id = ? ORDER BY id', [$ownerId]));
            $manager->clear();
            $restoredProfile = $manager->find(Profile::class, $profileId);
            self::assertInstanceOf(Profile::class, $restoredProfile);
            unset($document['community']);
            $connection->update('app_user', ['community_auto_share_final_goals' => 0], ['id' => $ownerId]);
            $document['milestones'][] = [
                'title' => 'Jalon importé sans identité', 'description' => null, 'type' => 'Poids',
                'targetValue' => 96, 'achievedAt' => null,
            ];
            $backup->importProfile($restoredProfile, json_encode($document, JSON_THROW_ON_ERROR));
            self::assertSame(0, (int) $connection->fetchOne('SELECT community_auto_share_final_goals FROM app_user WHERE id = ?', [$ownerId]));
            self::assertSame($sharesBeforeRestore, $connection->fetchAllAssociative('SELECT id, source_key, state FROM community_publication WHERE author_id = ? ORDER BY id', [$ownerId]));
            self::assertSame($milestoneKey, $connection->fetchOne(
                'SELECT goal.id FROM weight_goal_history goal JOIN milestone ON milestone.id = goal.milestone_id WHERE goal.owner_id = ? AND milestone.title = ?',
                [$ownerId, 'Titre privé 90 kg'],
            ));
            self::assertSame(0, (int) $connection->fetchOne(
                'SELECT goal.shareable FROM weight_goal_history goal JOIN milestone ON milestone.id = goal.milestone_id WHERE goal.owner_id = ? AND milestone.title = ?',
                [$ownerId, 'Jalon importé sans identité'],
            ));
            self::assertSame(1, (int) $connection->fetchOne(
                "SELECT COUNT(*) FROM achievement_unlock WHERE user_id = ? AND achievement_id = 'goal-reached'", [$ownerId],
            ));
        } finally {
            $connection->delete('app_user', ['id' => $ownerId]);
        }
    }
}
