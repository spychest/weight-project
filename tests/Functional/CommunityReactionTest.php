<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Community\CommunityPublicationType;
use App\Entity\Profile;
use App\Entity\User;
use App\Service\Community\CommunityPublicationProjection;
use App\Tests\Fixture\CommunityTestSource;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CommunityReactionTest extends WebTestCase
{
    public function testReactionControlsSummaryVisibilityAndProgressiveDetails(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }

        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $database = $manager->getConnection();
        $members = [];
        for ($index = 0; $index <= 23; ++$index) {
            $member = (new User())->setEmail('reaction-'.bin2hex(random_bytes(6)).'@example.test');
            $profile = (new Profile())->setUser($member)->setDisplayName('Membre '.str_pad((string) $index, 2, '0', STR_PAD_LEFT))
                ->setHeight(173)->setBiologicalGender('female')->setBirthDate(new \DateTimeImmutable('2000-01-03'))
                ->setStartingWeight(177)->setTargetWeight(147);
            $manager->persist($member);
            $manager->persist($profile);
            $members[] = $member;
        }
        $manager->flush();

        try {
            $source = new CommunityTestSource(CommunityPublicationType::Milestone);
            $source->owners['reaction-test'] = [(int) $members[0]->getId()];
            self::getContainer()->set(CommunityPublicationProjection::class, new CommunityPublicationProjection(['milestone' => $source]));
            $database->insert('community_publication', [
                'author_id' => $members[0]->getId(), 'type' => 'milestone', 'source_key' => 'reaction-test',
                'published_at' => '2026-07-25 12:00:00', 'state' => 'visible',
            ]);
            $id = (int) $database->lastInsertId();
            $publicationUrl = '/community/publications/'.$id;
            $reactionUrl = $publicationUrl.'/reactions';
            $client->request('GET', $reactionUrl);
            self::assertResponseRedirects('/login');
            $client->loginUser($members[1]);
            $page = $client->request('GET', $publicationUrl.'?format=html');
            self::assertSelectorCount(3, 'button[data-reaction-type]');
            self::assertSelectorNotExists('[data-reaction-details]');
            $token = $page->filter('[data-reaction-type="encourage"]')->attr('data-reaction-token');
            self::assertNotEmpty($token);
            $client->request('POST', $reactionUrl, ['type' => 'encourage', 'enabled' => '1']);
            self::assertResponseStatusCodeSame(403);

            $setReaction = static function (string $type, string $enabled) use ($client, $reactionUrl, $token): void {
                $client->request('POST', $reactionUrl, ['_token' => $token, 'type' => $type, 'enabled' => $enabled]);
            };
            foreach (['encourage', 'encourage', 'thank'] as $type) {
                $setReaction($type, '1');
                self::assertResponseIsSuccessful();
                self::assertSelectorTextSame('[data-reaction-type="'.$type.'"][aria-pressed="true"] .community-reaction-count', '1');
            }
            self::assertSelectorTextContains('[data-reaction-details]', 'Membre 01');
            self::assertStringNotContainsString('example.test', (string) $client->getResponse()->getContent());
            $database->update('community_reaction', ['reacted_at' => '2026-07-26 10:00:00'], ['publication_id' => $id, 'type' => 'encourage']);
            $database->update('community_reaction', ['reacted_at' => '2026-07-26 12:00:00'], ['publication_id' => $id, 'type' => 'thank']);
            for ($index = 2; $index <= 23; ++$index) {
                $database->insert('community_reaction', [
                    'publication_id' => $id, 'user_id' => $members[$index]->getId(), 'type' => 'encourage',
                    'reacted_at' => sprintf('2026-07-26 11:%02d:00', $index),
                ]);
            }
            $client->request('GET', $publicationUrl.'?format=html');
            self::assertSelectorTextContains('[data-reaction-details]', 'Membre 01, Membre 02, Membre 03 et 20 autres');
            $setReaction('encourage', '0');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('[data-reaction-type="encourage"][aria-pressed="false"] .community-reaction-count', '22');
            self::assertSelectorTextContains('[data-reaction-details]', 'Membre 02, Membre 03, Membre 04 et 20 autres');

            $database->update('app_user', ['community_enabled' => 0], ['id' => $members[2]->getId()]);
            $details = $client->request('GET', $reactionUrl);
            self::assertResponseIsSuccessful();
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertSame(['Encourager (21)', 'Remercier (1)'], $details->filter('h3')->each(static fn ($heading) => $heading->text()));
            self::assertSelectorCount(20, '.community-reaction-group:first-child .community-author');
            self::assertStringNotContainsString('Membre 02', $details->text());
            $next = $details->filter('[data-reaction-more]')->attr('data-reaction-more');
            self::assertNotNull($next);
            $client->request('GET', $next);
            self::assertSelectorCount(1, '.community-author');
            self::assertSelectorTextContains('.community-author', 'Membre 23');
            self::assertSelectorNotExists('[data-reaction-more]');
            $database->update('app_user', ['community_enabled' => 1], ['id' => $members[2]->getId()]);
            $client->request('GET', $reactionUrl);
            self::assertSelectorTextContains('.community-reaction-group:first-child', 'Membre 02');

            $client->loginUser($members[0]);
            $client->request('GET', $publicationUrl.'?format=html');
            self::assertSelectorCount(3, '[data-reaction-type][disabled]');
            $setReaction('thank', '1');
            self::assertResponseStatusCodeSame(404);
            $client->loginUser($members[1]);
            $database->update('app_user', ['community_enabled' => 0], ['id' => $members[1]->getId()]);
            $client->request('GET', $reactionUrl);
            self::assertResponseStatusCodeSame(404);
        } finally {
            foreach ($members as $member) {
                $database->delete('app_user', ['id' => $member->getId()]);
            }
        }
    }
}
