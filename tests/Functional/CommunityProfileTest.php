<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Community\CommunityPublicationType;
use App\Entity\Profile;
use App\Entity\User;
use App\Kernel;
use App\Service\Community\CommunityPublicationProjection;
use App\Tests\Fixture\CommunityTestSource;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CommunityProfileTest extends WebTestCase
{
    protected static function createKernel(array $options = []): Kernel
    {
        return new Kernel('test', true);
    }

    public function testManualSharingRequiresConfirmationAndRechecksSourceOwnership(): void
    {
        $this->requireCommunityDatabase();
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $member = $this->createAccount($manager, 'Camille');
        $client->loginUser($member);
        $source = new CommunityTestSource(CommunityPublicationType::Recipe);
        self::getContainer()->set(CommunityPublicationProjection::class, new CommunityPublicationProjection([$source]));
        $url = '/community/publications/source/recipe/123';
        try {
            $client->request('GET', '/community/publications/source/achievement/recipes-1');
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);

            $source->owners['123'] = [(int) $member->getId()];
            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $preview = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('share', $preview['state']);
            self::assertSame(['label' => 'Partage d’une recette'], $preview['preview']);
            $client->request('POST', $url, ['confirmed' => '1']);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $url, ['_token' => $preview['_token']]);
            self::assertResponseStatusCodeSame(422);

            $confirmation = ['_token' => $preview['_token'], 'confirmed' => '1'];
            $source->owners['123'] = [-1];
            $client->request('POST', $url, $confirmation);
            self::assertResponseStatusCodeSame(404);
            self::assertTrue($source->lastReadForUpdate);
            $source->owners['123'] = [(int) $member->getId()];
            $client->request('POST', $url, $confirmation);
            self::assertResponseIsSuccessful();
            $published = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('view', $published['state']);
            self::assertSame($preview['preview'], $published['preview']);
            $client->request('POST', $url, $confirmation);
            self::assertResponseIsSuccessful();
            self::assertSame($published['publicationId'], json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['publicationId']);

            $client->request('GET', $published['url']);
            self::assertResponseIsSuccessful();
            $detail = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($preview['preview']['label'], $detail['label']);
            $client->request('POST', $published['url'].'/withdraw', ['_token' => $detail['withdrawToken']]);
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', $published['url'].'/withdraw', ['_token' => $detail['withdrawToken'], 'confirmed' => '1']);
            self::assertResponseIsSuccessful();
            $client->request('GET', $published['url']);
            self::assertResponseStatusCodeSame(404);
            $client->request('POST', $url, $confirmation);
            self::assertResponseIsSuccessful();
            self::assertSame('already_shared', json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['state']);
        } finally {
            $manager->getConnection()->delete('app_user', ['id' => $member->getId()]);
        }
    }

    public function testProfileProjectsSafeIdentityAndPaginatesVisiblePublicationsWithoutExtraQueries(): void
    {
        $this->requireCommunityDatabase();
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $member = $this->createAccount($manager, 'Camille');
        $viewer = $this->createAccount($manager, 'Étoile');
        $memberId = $member->getId();
        $viewerId = $viewer->getId();
        $profileId = $member->getProfile()?->getId();
        $profileUrl = '/community/profile/'.$memberId;
        $achievementSource = new CommunityTestSource(CommunityPublicationType::Achievement);
        $recipeSource = new CommunityTestSource(CommunityPublicationType::Recipe);
        self::getContainer()->set(CommunityPublicationProjection::class, new CommunityPublicationProjection([$achievementSource, $recipeSource]));
        $avatarFilename = 'community-test-'.bin2hex(random_bytes(6)).'.png';
        $directory = self::getContainer()->getParameter('kernel.project_dir').'/public/uploads/profiles';
        $avatarPath = $directory.'/'.$avatarFilename;
        $avatar = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLrtAAAAABJRU5ErkJggg==', true);
        self::assertIsString($avatar);
        try {
            $client->request('GET', $profileUrl);
            self::assertResponseRedirects('/login');
            $client->loginUser($viewer);
            $client->request('GET', $profileUrl);
            $client->enableProfiler();
            $client->request('GET', $profileUrl);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('main h1', 'Camille');
            self::assertSelectorTextContains('[data-community-avatar-fallback]', 'C');
            self::assertSelectorTextContains('[data-community-publications]', 'Aucune publication à afficher.');
            $emptyProfile = $client->getProfile();
            self::assertNotFalse($emptyProfile);
            $emptyQueryCount = $emptyProfile->getCollector('db')->getQueryCount();

            for ($index = 1; $index <= 24; ++$index) {
                $sourceKey = $index === 24 ? '24' : 'private-'.$index;
                $source = $index === 24 ? $recipeSource : $achievementSource;
                $source->owners[$sourceKey] = [(int) $memberId];
                $connection->insert('community_publication', [
                    'author_id' => $memberId, 'type' => $index === 24 ? 'recipe' : 'achievement', 'source_key' => $sourceKey,
                    'state' => match ($index) { 1 => 'withdrawn', 2 => 'invalidated', default => 'visible' },
                    'published_at' => $index === 24 ? '2026-07-26 12:00:00' : '2026-07-27 12:00:00',
                ]);
            }
            $connection->insert('community_publication', [
                'author_id' => $viewerId, 'type' => 'recipe', 'source_key' => '42', 'state' => 'visible', 'published_at' => '2026-07-28 12:00:00',
            ]);
            $client->enableProfiler();
            $crawler = $client->request('GET', $profileUrl);
            self::assertResponseIsSuccessful();
            self::assertSelectorCount(20, '[data-community-publication]');
            self::assertSelectorCount(20, '[data-community-publication] .community-author[href="'.$profileUrl.'"]');
            self::assertSelectorNotExists('[data-community-avatar]');
            $fullProfile = $client->getProfile();
            self::assertNotFalse($fullProfile);
            self::assertGreaterThan(0, $emptyQueryCount);
            // A fixed query budget covers the profile, its visibility check, the batch, and reaction summaries.
            self::assertLessThanOrEqual($emptyQueryCount + 5, $fullProfile->getCollector('db')->getQueryCount());
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
            foreach ([$member->getEmail(), '2000-01-03', '111.234', 'private-', 'private-google-path', 'Sexe biologique'] as $privateValue) {
                self::assertStringNotContainsString($privateValue, (string) $client->getResponse()->getContent());
            }
            self::assertSelectorTextSame('[data-community-publication] h2', 'Partage d’un accomplissement');
            $nextUrl = $crawler->selectLink('Afficher plus de publications')->link()->getUri();
            $client->request('GET', $nextUrl.'&fragment=1');
            self::assertResponseIsSuccessful();
            self::assertSelectorCount(2, '[data-community-publication]');
            self::assertSelectorTextSame('[data-community-publication]:last-child h2', 'Partage d’une recette');
            self::assertSelectorNotExists('[data-community-load-more]');
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));

            if (!is_dir($directory)) {
                mkdir($directory, 0777, true);
            }
            file_put_contents($avatarPath, $avatar);
            $connection->update('profile', ['display_name' => 'Camille Rivière', 'avatar_filename' => $avatarFilename], ['id' => $profileId]);
            $client->request('GET', $profileUrl);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('main h1', 'Camille Rivière');
            self::assertSelectorExists('img[data-community-avatar][src="'.$profileUrl.'/avatar"]');
            self::assertStringNotContainsString($avatarFilename, (string) $client->getResponse()->getContent());
            $client->request('GET', $profileUrl.'/avatar');
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'image/png');
            self::assertSame($avatar, $client->getResponse()->getContent());
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));

            $connection->update('profile', ['avatar_filename' => null, 'google_avatar_url' => 'https://lh3.googleusercontent.com/private-google-path'], ['id' => $profileId]);
            $client->request('GET', $profileUrl);
            self::assertSelectorExists('img[data-community-avatar][src="'.$profileUrl.'/avatar"]');
            self::assertStringNotContainsString('googleusercontent.com', (string) $client->getResponse()->getContent());

            foreach ([
                [$memberId, ['community_enabled' => 0], ['community_enabled' => 1]],
                [$memberId, ['suspended_at' => '2026-07-27 13:00:00'], ['suspended_at' => null]],
                [$viewerId, ['community_enabled' => 0], ['community_enabled' => 1]],
            ] as [$accountId, $disable, $restore]) {
                $connection->update('app_user', $disable, ['id' => $accountId]);
                foreach ([$profileUrl, $nextUrl.'&fragment=1', $profileUrl.'/avatar'] as $privateUrl) {
                    $client->request('GET', $privateUrl);
                    self::assertResponseStatusCodeSame(404);
                    self::assertSame('Profil introuvable.', $client->getResponse()->getContent());
                    self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
                }
                $connection->update('app_user', $restore, ['id' => $accountId]);
            }
        } finally {
            if (is_file($avatarPath)) {
                unlink($avatarPath);
            }
            foreach ([$memberId, $viewerId] as $accountId) {
                $connection->delete('app_user', ['id' => $accountId]);
            }
        }
    }

    public function testCommunityNavigationDisplaysOnlyTheAuthenticatedUsersAvatar(): void
    {
        $this->requireCommunityDatabase();
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $viewer = $this->createAccount($manager, 'Étoile');
        $member = $this->createAccount($manager, 'Camille');
        $viewer->setRoles(['ROLE_ADMIN']);
        $manager->flush();
        $viewerId = $viewer->getId();
        $memberId = $member->getId();
        $source = new CommunityTestSource(CommunityPublicationType::Milestone);
        $source->owners['navigation-avatar'] = [(int) $memberId];
        self::getContainer()->set(CommunityPublicationProjection::class, new CommunityPublicationProjection([$source]));
        $connection->insert('community_publication', ['author_id' => $memberId, 'type' => 'milestone', 'source_key' => 'navigation-avatar',
            'state' => 'visible', 'published_at' => '2026-07-26 12:00:00']);
        $publication = $connection->lastInsertId();
        $filename = 'navigation-test-'.bin2hex(random_bytes(6)).'.png';
        $directory = dirname(__DIR__, 2).'/public/uploads/profiles';
        $file = $directory.'/'.$filename;
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLrtAAAAABJRU5ErkJggg==', true);
        self::assertIsString($png);
        $identities = ':is(.authenticated-user-identity, .mobile-navigation-identity)';

        try {
            $client->request('GET', '/account/avatar');
            self::assertResponseRedirects('/login');
            $client->loginUser($viewer);
            if (!is_dir($directory)) {
                mkdir($directory, 0777, true);
            }
            file_put_contents($file, $png);
            $connection->update('profile', ['avatar_filename' => $filename], ['user_id' => $viewerId]);
            foreach (['/community', '/community/profile/'.$memberId, '/community/publications/'.$publication.'?format=html', '/notifications', '/admin/community'] as $url) {
                $client->request('GET', $url);
                self::assertResponseIsSuccessful();
                self::assertSelectorCount(2, $identities.' img[src="/account/avatar"][hidden]');
                self::assertSelectorCount(2, $identities.' .navigation-avatar-fallback');
                self::assertStringNotContainsString($filename, (string) $client->getResponse()->getContent());
            }
            $client->request('GET', '/account/avatar');
            self::assertResponseIsSuccessful();
            self::assertSame($png, $client->getResponse()->getContent());
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $client->request('GET', '/account');
            self::assertSelectorCount(2, $identities.' img[src="/uploads/profiles/'.$filename.'"]');

            $googleUrl = 'https://lh3.googleusercontent.com/navigation-test';
            $connection->update('profile', ['avatar_filename' => null, 'google_avatar_url' => $googleUrl], ['user_id' => $viewerId]);
            $connection->update('app_user', ['community_enabled' => 0], ['id' => $viewerId]);
            $client->request('GET', '/notifications');
            self::assertSelectorCount(2, $identities.' img[src="/account/avatar"]');
            self::assertStringNotContainsString($googleUrl, (string) $client->getResponse()->getContent());
            $connection->update('profile', ['google_avatar_url' => null], ['user_id' => $viewerId]);
            $client->request('GET', '/notifications');
            self::assertSelectorNotExists($identities.' img');
            self::assertSelectorCount(2, $identities.' .navigation-avatar-fallback');
            self::assertSelectorTextSame('.mobile-navigation-identity .navigation-avatar-fallback', 'É');
            $client->request('GET', '/account/avatar');
            self::assertResponseStatusCodeSame(404);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            foreach ([$viewerId, $memberId] as $accountId) {
                $connection->delete('app_user', ['id' => $accountId]);
            }
        }
    }

    private function createAccount(EntityManagerInterface $manager, string $displayName): User
    {
        $user = (new User())->setEmail('community-profile-'.bin2hex(random_bytes(6)).'@example.test');
        $profile = (new Profile())->setUser($user)->setDisplayName($displayName)->setHeight(173)->setBiologicalGender('female')
            ->setBirthDate(new \DateTimeImmutable('2000-01-03'))->setStartingWeight(111.234)->setTargetWeight(89);
        $manager->persist($user);
        $manager->persist($profile);
        $manager->flush();

        return $user;
    }

    private function requireCommunityDatabase(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }
    }
}
