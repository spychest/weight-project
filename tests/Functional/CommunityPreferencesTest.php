<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Community\CommunityPreference;
use App\Community\CommunityPublicationType;
use App\Entity\User;
use App\Kernel;
use App\Service\Community\CommunityAccessPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CommunityPreferencesTest extends WebTestCase
{
    protected static function createKernel(array $options = []): Kernel
    {
        return new Kernel('test', true);
    }

    public function testNewAccountsUseExpectedDefaults(): void
    {
        $preferences = (new User())->getCommunityPreferences();
        $values = array_map($preferences->isEnabled(...), CommunityPreference::cases());
        self::assertSame([true, true, false, false, false, true, true], $values);
    }

    public function testAccountPreferencesAreIndependentAndDisablingRequiresConfirmation(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }

        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setEmail('community-prefs-'.bin2hex(random_bytes(6)).'@example.test');
        $manager->persist($user);
        $manager->flush();
        $client->loginUser($user);

        try {
            $crawler = $client->request('GET', '/account?tab=preferences');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('#community-secondary-settings:not([hidden])');
            self::assertSelectorCount(7, '#community-settings input[name="value"]');
            self::assertSelectorCount(4, '#community-settings input[name="value"][checked]');
            $submit = static function (string $key, string $value, array $extras = []) use ($client, $crawler): void {
                $form = $crawler->filter('#community-'.$key)->closest('form');
                self::assertNotNull($form);
                $token = $form->filter('input[name="_token"]')->attr('value');
                $client->request('POST', '/account/community/preferences', $extras + [
                    'preference' => $key, 'value' => $value, '_token' => $token,
                ], server: ['HTTP_ACCEPT' => 'application/json']);
            };

            $submit('autoShareMilestones', '1', ['_token' => 'invalid']);
            self::assertResponseStatusCodeSame(403);
            $submit('autoShareMilestones', '1');
            self::assertResponseIsSuccessful();
            self::assertTrue(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['value']);
            $submit('autoShareAchievements', '1');
            self::assertResponseIsSuccessful();
            $submit('reactionNotifications', '0');
            self::assertResponseIsSuccessful();
            $submit('enabled', '0');
            self::assertResponseStatusCodeSame(422);

            $access = self::getContainer()->get(CommunityAccessPolicy::class);
            $currentUser = $this->loadUser($manager, $user);
            self::assertTrue($access->canParticipate($currentUser));
            self::assertFalse($access->canSuggestSharing($currentUser));
            self::assertTrue($access->canAutoShare($currentUser, CommunityPublicationType::Milestone));
            self::assertFalse($access->canAutoShare($currentUser, CommunityPublicationType::FinalGoal));
            self::assertTrue($access->canAutoShare($currentUser, CommunityPublicationType::Achievement));
            self::assertFalse($access->canReceiveReactionNotifications($currentUser));
            self::assertTrue($access->canSeeUnreadCount($currentUser));
            $mode = $crawler->filter('#achievement-settings form')->form(['mode' => 'hidden']);
            $client->request('POST', $mode->getUri(), $mode->getPhpValues(), server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            $currentUser = $this->loadUser($manager, $user);
            self::assertFalse($access->canAutoShare($currentUser, CommunityPublicationType::Achievement));
            self::assertTrue($currentUser->getCommunityPreferences()->isEnabled(CommunityPreference::AutoShareAchievements));

            $submit('enabled', '0', ['confirmDisable' => '1']);
            self::assertResponseIsSuccessful();
            self::assertFalse($access->canAutoShare($this->loadUser($manager, $user), CommunityPublicationType::Milestone));
            $submit('autoShareFinalGoals', '1');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/account?tab=preferences');
            self::assertSelectorExists('#community-secondary-settings[hidden]');
            self::assertSelectorExists('#community-autoShareMilestones[checked]');
            self::assertSelectorExists('#community-autoShareFinalGoals:not([checked])');

            $submit('enabled', '1');
            self::assertResponseIsSuccessful();
            $client->request('GET', '/account?tab=preferences');
            self::assertSelectorExists('#community-secondary-settings:not([hidden])');
            self::assertSelectorExists('#community-autoShareAchievements[checked]');
            self::assertSelectorExists('#community-reactionNotifications:not([checked])');
            self::assertSame(0, (int) $manager->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM community_publication WHERE author_id = ?', [$user->getId()],
            ));
        } finally {
            $manager->getConnection()->delete('app_user', ['id' => $user->getId()]);
        }
    }

    private function loadUser(EntityManagerInterface $manager, User $fixture): User
    {
        $user = $manager->find(User::class, $fixture->getId());
        self::assertInstanceOf(User::class, $user);
        $manager->refresh($user);

        return $user;
    }
}
