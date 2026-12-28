<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Profile;
use App\Entity\Recipe;
use App\Entity\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CommunityBlockTest extends WebTestCase
{
    public function testBlockOnlyAffectsCommunityAndOnlyItsAuthorCanLiftIt(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }

        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $database = $manager->getConnection();
        $members = [];
        $recipes = [];
        foreach (['Pivoine', 'Mélisse', 'Verveine', 'Romarin'] as $name) {
            $user = (new User())->setEmail('block-'.bin2hex(random_bytes(6)).'@example.test');
            $profile = (new Profile())->setUser($user)->setDisplayName($name)->setHeight(173)->setBiologicalGender('female')
                ->setBirthDate(new \DateTimeImmutable('2000-01-03'))->setStartingWeight(177)->setTargetWeight(147);
            $recipe = (new Recipe())->setProfile($profile)->setTitle('Recette de '.$name);
            $manager->persist($user);
            $manager->persist($profile);
            $manager->persist($recipe);
            $members[] = $user;
            $recipes[] = $recipe;
        }
        $manager->flush();
        [$first, $second, $observer, $reader] = $members;
        $profileUrl = static fn (User $member): string => '/community/profile/'.$member->getId();
        $publicationIds = [];

        try {
            foreach ([0, 1, 2] as $index) {
                $database->insert('community_publication', [
                    'author_id' => $members[$index]->getId(), 'type' => 'recipe', 'source_key' => (string) $recipes[$index]->getId(),
                    'published_at' => '2026-07-26 10:00:00', 'state' => 'visible',
                ]);
                $publicationIds[] = (int) $database->lastInsertId();
            }
            [$firstPublication, $secondPublication, $thirdPublication] = $publicationIds;
            $reactionDate = '2026-07-26 11:00:00';
            foreach ([[$first, $secondPublication], [$second, $firstPublication], [$first, $thirdPublication], [$second, $thirdPublication]] as [$reactor, $publicationId]) {
                $database->insert('community_reaction', [
                    'user_id' => $reactor->getId(), 'publication_id' => $publicationId, 'type' => 'encourage', 'reacted_at' => $reactionDate,
                ]);
            }
            $publicationUrl = static fn (int $id): string => '/community/publications/'.$id;
            $client->loginUser($second);
            $page = $client->request('GET', $profileUrl($first));
            $reciprocalForm = $page->filter('.account-header')->selectButton('Confirmer le blocage')->form();
            $reactionPage = $client->request('GET', $publicationUrl($firstPublication).'?format=html');
            $reactionToken = $reactionPage->filter('[data-reaction-type="encourage"]')->attr('data-reaction-token');
            $client->loginUser($first);
            $client->request('GET', $profileUrl($first));
            self::assertSelectorNotExists('.account-header .community-block-action');
            $ownToken = $reciprocalForm->getPhpValues()['_token'];
            $client->request('POST', $profileUrl($first).'/block', ['confirmBlock' => '1', '_token' => $ownToken]);
            self::assertResponseStatusCodeSame(404);
            $page = $client->request('GET', $publicationUrl($secondPublication).'?format=html');
            $blockForm = $page->selectButton('Confirmer le blocage')->form();
            $client->request('POST', $blockForm->getUri(), ['_token' => $blockForm->getPhpValues()['_token']]);
            self::assertResponseStatusCodeSame(404);
            $client->submit($blockForm);
            self::assertResponseRedirects('/community', 303);
            $client->submit($blockForm);
            self::assertResponseRedirects('/community', 303);
            try {
                $database->insert('community_block', ['blocker_id' => $first->getId(), 'blocked_id' => $second->getId()]);
                self::fail('Un doublon doit être refusé par la base.');
            } catch (UniqueConstraintViolationException) {
                self::assertSame(1, (int) $database->fetchOne('SELECT COUNT(*) FROM community_block WHERE blocker_id = ?', [$first->getId()]));
            }
            $client->followRedirect();
            self::assertSelectorNotExists('[data-community-publication="'.$secondPublication.'"]');
            $client->request('GET', $profileUrl($second));
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $profileUrl($second).'/avatar');
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $publicationUrl($secondPublication));
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $publicationUrl($secondPublication).'/reactions');
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $publicationUrl($thirdPublication).'?format=html');
            self::assertSelectorTextSame('[data-reaction-type="encourage"] .community-reaction-count', '1');
            self::assertSelectorTextNotContains('[data-reaction-details]', 'Mélisse');
            $client->request('GET', $publicationUrl($thirdPublication).'/reactions?type=encourage');
            self::assertSelectorTextContains('.community-author', 'Pivoine');
            self::assertSelectorTextNotContains('.community-author', 'Mélisse');
            $client->request('GET', '/recipes/'.$recipes[1]->getId());
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', 'Recette de Mélisse');

            $client->loginUser($second);
            $client->request('GET', $profileUrl($first));
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $publicationUrl($firstPublication).'?format=html');
            self::assertResponseStatusCodeSame(404);
            $client->request('POST', $publicationUrl($firstPublication).'/reactions', [
                '_token' => $reactionToken, 'type' => 'encourage', 'enabled' => '0',
            ]);
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $publicationUrl($thirdPublication).'?format=html');
            self::assertSelectorTextSame('[data-reaction-type="encourage"] .community-reaction-count', '1');
            self::assertSelectorTextNotContains('[data-reaction-details]', 'Pivoine');
            $client->request('GET', '/account?tab=preferences');
            self::assertSelectorTextContains('#community-blocked-members', 'Aucun utilisateur bloqué');
            $client->request('POST', '/account/community/blocked/'.$first->getId().'/unblock', ['confirmBlock' => '1']);
            self::assertResponseStatusCodeSame(404);
            $client->submit($reciprocalForm);
            self::assertResponseRedirects('/community', 303);

            $client->loginUser($reader);
            $client->request('GET', $publicationUrl($thirdPublication).'?format=html');
            self::assertSelectorTextSame('[data-reaction-type="encourage"] .community-reaction-count', '2');
            $client->request('GET', $publicationUrl($firstPublication).'/reactions');
            self::assertSelectorTextContains('.community-author', 'Mélisse');

            $unblock = static function (User $actor, string $blockedName) use ($client): void {
                $client->loginUser($actor);
                $account = $client->request('GET', '/account?tab=preferences');
                self::assertSelectorTextContains('#community-blocked-members', $blockedName);
                self::assertSelectorNotExists('#community-blocked-members a');
                self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
                $client->submit($account->selectButton('Confirmer le déblocage')->form());
                self::assertResponseRedirects('/account?tab=preferences#community-blocked-members', 303);
            };
            $unblock($first, 'Mélisse');
            $client->request('GET', $profileUrl($second));
            self::assertResponseStatusCodeSame(404);
            $unblock($second, 'Pivoine');
            $client->request('GET', $publicationUrl($thirdPublication).'?format=html');
            self::assertSelectorTextSame('[data-reaction-type="encourage"] .community-reaction-count', '2');
            $client->request('GET', $profileUrl($first));
            self::assertResponseIsSuccessful();
            self::assertSame([$reactionDate], $database->fetchFirstColumn('SELECT DISTINCT reacted_at FROM community_reaction WHERE publication_id IN (?, ?, ?)', $publicationIds));

            $client->submit($reciprocalForm);
            $database->update('app_user', ['community_enabled' => 0], ['id' => $first->getId()]);
            $unblock($second, 'Pivoine');
            $client->request('GET', $profileUrl($first));
            self::assertResponseStatusCodeSame(404);
            $database->insert('community_block', ['blocker_id' => $first->getId(), 'blocked_id' => $second->getId()]);
            $database->insert('community_block', ['blocker_id' => $second->getId(), 'blocked_id' => $first->getId()]);
            $database->delete('app_user', ['id' => $second->getId()]);
            self::assertSame(0, (int) $database->fetchOne('SELECT COUNT(*) FROM community_block WHERE blocker_id = ? OR blocked_id = ?', [$second->getId(), $second->getId()]));
        } finally {
            foreach ($members as $member) {
                $database->delete('app_user', ['id' => $member->getId()]);
            }
        }
    }
}
