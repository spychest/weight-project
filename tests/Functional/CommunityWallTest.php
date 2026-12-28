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

final class CommunityWallTest extends WebTestCase
{
    protected static function createKernel(array $options = []): Kernel
    {
        return new Kernel('test', true);
    }

    public function testChronologicalFeedFiltersPaginationRefreshAndWithdrawal(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $database = $manager->getConnection();
        $accounts = [];
        for ($index = 0; $index < 6; ++$index) {
            $user = (new User())->setEmail('wall-'.bin2hex(random_bytes(6)).'@example.test');
            $profile = (new Profile())->setUser($user)->setDisplayName('Membre '.$index)->setHeight(173)->setBiologicalGender('female')
                ->setBirthDate(new \DateTimeImmutable('2000-01-03'))->setStartingWeight(177)->setTargetWeight(147);
            $manager->persist($user);
            $manager->persist($profile);
            $accounts[] = $user;
        }
        $manager->flush();
        $viewer = $accounts[0];
        $sources = [];
        foreach (CommunityPublicationType::cases() as $type) {
            $sources[$type->value] = new CommunityTestSource($type);
        }
        self::getContainer()->set(CommunityPublicationProjection::class, new CommunityPublicationProjection($sources));
        $insert = static function (User $author, string $type, string $key, string $date, string $state = 'visible', bool $eligible = true) use ($database, $sources): string {
            $database->insert('community_publication', ['author_id' => $author->getId(), 'type' => $type, 'source_key' => $key, 'published_at' => $date, 'state' => $state]);
            if ($eligible) {
                $sources[$type]->owners[$key] = [(int) $author->getId()];
            }

            return (string) $database->lastInsertId();
        };
        try {
            $client->request('GET', '/community');
            self::assertResponseRedirects('/login');
            $client->loginUser($viewer);
            $client->request('GET', '/community');
            self::assertSelectorTextContains('main', 'Il n’y a encore aucune publication');
            $client->enableProfiler();
            $client->request('GET', '/community');
            $emptyProfile = $client->getProfile();
            self::assertNotFalse($emptyProfile);
            $emptyQueries = $emptyProfile->getCollector('db')->getQueryCount();

            $own = $insert($viewer, 'recipe', '1', '2026-07-26 13:00:00');
            $expected = [$own];
            $types = array_keys($sources);
            for ($index = 1; $index <= 22; ++$index) {
                $expected[] = $insert($accounts[1 + $index % 4], $types[$index % 4], 'source-'.$index, '2026-07-25 12:00:00');
            }
            $expected = [$own, ...array_reverse(array_slice($expected, 1))];
            $insert($accounts[1], 'recipe', 'invalid', '2026-07-27 12:00:00', eligible: false);
            $insert($accounts[1], 'recipe', 'hidden', '2026-07-27 12:00:00', 'hidden');
            $insert($accounts[5], 'recipe', 'disabled', '2026-07-27 12:00:00');
            $database->update('app_user', ['community_enabled' => 0], ['id' => $accounts[5]->getId()]);

            $client->enableProfiler();
            $page = $client->request('GET', '/community');
            self::assertResponseIsSuccessful();
            self::assertSelectorCount(2, 'nav a[data-community-navigation]');
            self::assertSelectorCount(4, 'button.community-filter[aria-pressed="true"]');
            self::assertSelectorCount(4, '.community-filter svg');
            self::assertSelectorCount(20, '[data-community-menu]');
            self::assertSame(array_slice($expected, 0, 20), $page->filter('[data-community-publication]')->extract(['data-community-publication']));
            self::assertSelectorCount(1, 'main button[name="confirmed"]');
            self::assertSelectorExists('[data-community-menu] button[name="confirmed"]');
            self::assertStringNotContainsString('177', $page->filter('main')->text());
            self::assertStringNotContainsString('@example.test', (string) $client->getResponse()->getContent());
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $fullProfile = $client->getProfile();
            self::assertNotFalse($fullProfile);
            self::assertLessThanOrEqual($emptyQueries + 5, $fullProfile->getCollector('db')->getQueryCount());
            $next = $page->selectLink('Afficher plus de publications')->link()->getUri();
            $fragment = $client->request('GET', $next.'&fragment=1');
            self::assertSame(array_slice($expected, 20), $fragment->filter('[data-community-publication]')->extract(['data-community-publication']));
            self::assertSelectorNotExists('[data-community-load-more]');

            $page = $client->request('GET', '/community');
            $client->submit($page->selectButton('Objectifs intermédiaires')->form());
            self::assertSelectorCount(3, 'button.community-filter[aria-pressed="true"]');
            $client->submit($client->getCrawler()->selectButton('Objectifs finaux')->form());
            self::assertSelectorCount(2, 'button.community-filter[aria-pressed="true"]');
            self::assertSelectorCount(11, '[data-community-publication]');
            $page = $client->request('GET', '/community');
            self::assertSelectorCount(11, '[data-community-publication]');
            $firstPage = explode('#', $page->selectLink('Actualiser')->link()->getUri(), 2)[0];
            $latest = $insert($accounts[1], 'recipe', 'latest', '2026-07-28 12:00:00');
            $refresh = $client->request('GET', $firstPage);
            self::assertSame($latest, $refresh->filter('[data-community-publication]')->first()->attr('data-community-publication'));
            self::assertSelectorCount(2, 'button.community-filter[aria-pressed="true"]');
            $client->request('GET', '/community?filter=1');
            self::assertSelectorTextContains('main', 'Sélectionne au moins un type');
            $client->request('GET', '/community');
            self::assertSelectorCount(0, 'button.community-filter[aria-pressed="true"]');

            $page = $client->request('GET', '/community?filter=1&types[]=recipe');
            $client->submit($page->selectButton('Confirmer le retrait')->form());
            self::assertResponseRedirects('/community', 303);
            self::assertSame('withdrawn', $database->fetchOne('SELECT state FROM community_publication WHERE id = ?', [$own]));
            $client->request('GET', '/community/publications/'.$own.'?format=html');
            self::assertResponseStatusCodeSame(404);
            self::assertSelectorTextContains('main', 'Cette publication n’est plus accessible.');
            $database->update('app_user', ['community_enabled' => 0], ['id' => $viewer->getId()]);
            $client->request('GET', '/community');
            self::assertResponseStatusCodeSame(404);
            self::assertSelectorNotExists('nav a[data-community-navigation]');
        } finally {
            foreach ($accounts as $account) {
                $database->delete('app_user', ['id' => $account->getId()]);
            }
        }
    }
}
