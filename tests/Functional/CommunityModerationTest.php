<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Community\CommunityModerationAction as Action;
use App\Community\CommunityModerationEvent;
use App\Community\CommunityPublicationType;
use App\Entity\Profile;
use App\Entity\Recipe;
use App\Entity\User;
use App\Service\Community\CommunityModeration;
use App\Service\Community\CommunityPublicationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class CommunityModerationTest extends WebTestCase
{
    public function testReportsDecisionsAccessAndRetention(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $database = $manager->getConnection();
        $members = [];
        foreach (['Auteur modéré', 'Déclarant secret', 'Second déclarant', 'Modérateur'] as $name) {
            $user = (new User())->setEmail('moderation-'.bin2hex(random_bytes(6)).'@example.test');
            $profile = (new Profile())->setUser($user)->setDisplayName($name)->setHeight(173)->setBiologicalGender('female')
                ->setBirthDate(new \DateTimeImmutable('2000-01-03'))->setStartingWeight(177)->setTargetWeight(147);
            $manager->persist($user);
            $manager->persist($profile);
            $members[] = $user;
        }
        [$author, $reporter, $second, $administrator] = $members;
        $administrator->setRoles(['ROLE_ADMIN']);
        $recipe = (new Recipe())->setProfile($author->getProfile())->setTitle('Recette modérée');
        $manager->persist($recipe);
        $manager->flush();
        $authorId = (int) $author->getId();
        $moderation = self::getContainer()->get(CommunityModeration::class);
        $events = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            CommunityModerationEvent::class,
            static function (CommunityModerationEvent $event) use (&$events): void { $events[] = $event->type; },
        );

        try {
            $share = self::getContainer()->get(CommunityPublicationService::class);
            $publication = $share->confirmManual($author, CommunityPublicationType::Recipe, (string) $recipe->getId(), true);
            self::assertNotNull($publication);
            $publicationId = $publication->getId();
            $publicationUrl = '/community/publications/'.$publicationId;
            $profileUrl = '/community/profile/'.$authorId;
            $client->loginUser($reporter);
            $client->request('GET', '/admin/community');
            self::assertResponseStatusCodeSame(403);
            $page = $client->request('GET', $publicationUrl.'?format=html');
            self::assertSelectorNotExists('option[value="impersonation"]');
            $reportForm = $page->selectButton('Confirmer le signalement')->form(['reason' => 'dangerous_for_health']);
            $payload = $reportForm->getPhpValues();
            $client->request('POST', $reportForm->getUri(), ['reason' => 'impersonation'] + $payload);
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', $reportForm->getUri(), ['confirmReport' => '0'] + $payload);
            self::assertResponseStatusCodeSame(422);
            $client->submit($reportForm);
            self::assertResponseStatusCodeSame(303);
            $client->submit($reportForm);
            self::assertResponseStatusCodeSame(303);
            $client->loginUser($second);
            $page = $client->request('GET', $publicationUrl.'?format=html');
            $client->submit($page->selectButton('Confirmer le signalement')->form(['reason' => 'spam']));
            self::assertResponseStatusCodeSame(303);
            self::assertSame(['report_opened'], $events);

            $caseId = (int) $database->fetchOne("SELECT id FROM community_moderation_case WHERE target_type = 'publication' AND target_id = ?", [$publicationId]);
            $client->request('GET', '/notifications');
            self::assertSelectorNotExists('a[href="/admin/community/'.$caseId.'"]');
            $client->request('GET', '/admin/community/'.$caseId);
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($administrator);
            $client->request('GET', '/notifications');
            self::assertSelectorCount(1, 'main a[href="/admin/community/'.$caseId.'"]');
            $client->request('GET', '/admin/community');
            self::assertSelectorTextContains('main', '2 signalement(s)');
            $page = $client->request('GET', '/admin/community/'.$caseId);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', 'Contenu dangereux pour la santé');
            self::assertStringNotContainsString('Déclarant secret', $page->text());
            self::assertStringNotContainsString('example.test', $page->text());
            self::assertStringNotContainsString('177', $page->text());
            for ($index = 0; $index < 25; ++$index) {
                $database->insert('community_report', [
                    'case_id' => $caseId, 'reporter_id' => $reporter->getId(),
                    'reason' => 'other', 'filed_at' => date('Y-m-d H:i:s'),
                ]);
                $database->insert('community_moderation_decision', [
                    'member_id' => $authorId, 'case_id' => $caseId, 'action' => 'dismiss',
                    'decided_at' => date('Y-m-d H:i:s'), 'purge_at' => date('Y-m-d H:i:s'),
                ]);
            }
            $database->insert('community_moderation_decision', [
                'member_id' => $authorId, 'case_id' => $caseId, 'action' => 'dismiss',
                'decided_at' => date('Y-m-d H:i:s'), 'purge_at' => date('Y-m-d H:i:s'),
            ]);
            $page = $client->request('GET', '/admin/community/'.$caseId);
            self::assertSelectorTextContains('#moderation-reports h2', '(27)');
            self::assertSelectorCount(25, '#moderation-reports li');
            self::assertSelectorCount(25, '#moderation-history li');
            $client->click($page->selectLink('Signalements suivants')->link());
            self::assertSelectorCount(2, '#moderation-reports li');
            $client->click($page->selectLink('Décisions suivantes')->link());
            self::assertSelectorCount(1, '#moderation-history li');
            $page = $client->request('GET', '/admin/community/'.$caseId);
            $decision = $page->selectButton('Appliquer')->form(['decision' => 'withdraw']);
            $client->submit($decision);
            self::assertResponseStatusCodeSame(422);
            $database->insert('community_reaction', ['publication_id' => $publicationId, 'user_id' => $reporter->getId(), 'type' => 'thank']);
            $client->submit($decision, ['confirmed' => '1']);
            self::assertResponseStatusCodeSame(303);
            self::assertSame('moderated', $database->fetchOne('SELECT state FROM community_publication WHERE id = ?', [$publicationId]));
            self::assertSame(0, (int) $database->fetchOne('SELECT COUNT(*) FROM community_reaction WHERE publication_id = ?', [$publicationId]));
            $managedAuthor = $manager->find(User::class, $authorId);
            self::assertNotNull($managedAuthor);
            self::assertNull($share->confirmManual($managedAuthor, CommunityPublicationType::Recipe, (string) $recipe->getId(), true));
            $client->request('GET', '/recipes/'.$recipe->getId());
            self::assertResponseIsSuccessful();

            $client->loginUser($reporter);
            $page = $client->request('GET', $profileUrl);
            $profileReport = $page->filter('.account-header')->selectButton('Confirmer le signalement')->form(['reason' => 'impersonation']);
            $client->submit($profileReport);
            self::assertResponseStatusCodeSame(303);
            $profileCase = (int) $database->fetchOne("SELECT MAX(id) FROM community_moderation_case WHERE target_type = 'profile' AND target_id = ?", [$authorId]);
            $moderation->decide($administrator, $profileCase, Action::Dismiss, null);
            $client->loginUser($second);
            $page = $client->request('GET', $profileUrl);
            $client->submit($page->filter('.account-header')->selectButton('Confirmer le signalement')->form(['reason' => 'spam']));
            self::assertResponseStatusCodeSame(303);
            $temporaryCase = (int) $database->fetchOne("SELECT MAX(id) FROM community_moderation_case WHERE target_type = 'profile' AND target_id = ?", [$authorId]);
            self::assertNotSame($profileCase, $temporaryCase);
            self::assertSame(2, (int) $database->fetchOne('SELECT COUNT(*) FROM community_notification WHERE recipient_id = ? AND case_id IN (?, ?)', [$administrator->getId(), $profileCase, $temporaryCase]));
            $until = new \DateTimeImmutable('+2 days');
            $secondRecipe = (new Recipe())->setProfile($manager->find(User::class, $authorId)?->getProfile())->setTitle('Autre recette');
            $manager->persist($secondRecipe);
            $manager->flush();
            $database->insert('community_publication', ['author_id' => $authorId, 'type' => 'recipe',
                'source_key' => (string) $secondRecipe->getId(), 'state' => 'visible', 'published_at' => '2026-07-26 10:00:00']);
            $restoredPublication = (int) $database->lastInsertId();
            $database->insert('community_reaction', ['publication_id' => $restoredPublication, 'user_id' => $reporter->getId(), 'type' => 'thank', 'reacted_at' => '2026-07-27 10:00:00']);
            $moderation->decide($administrator, $temporaryCase, Action::SuspendTemporary, $until);
            $client->request('GET', $profileUrl);
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', '/community/publications/'.$restoredPublication.'/reactions');
            self::assertResponseStatusCodeSame(404);
            $author = $manager->find(User::class, $authorId);
            self::assertNotNull($author);
            $manager->refresh($author);
            $client->loginUser($author);
            $client->request('GET', '/community');
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', '/dashboard');
            self::assertResponseIsSuccessful();
            $page = $client->request('GET', '/account?tab=preferences');
            $token = $page->filter('#community-enabled')->closest('form')->filter('input[name="_token"]')->attr('value');
            $client->request('POST', '/account/community/preferences', ['_token' => $token, 'preference' => 'enabled', 'value' => '1'], server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(403);
            $moderation->clean($until->modify('+1 day'));
            $moderation->clean($until->modify('+1 day'));
            self::assertCount(1, array_keys($events, 'sanction_expired', true));
            $client->request('GET', '/community');
            self::assertResponseIsSuccessful();
            $client->request('GET', '/community/publications/'.$restoredPublication.'/reactions');
            self::assertSelectorTextContains('.community-author', 'Déclarant secret');
            self::assertSame('2026-07-26 10:00:00', $database->fetchOne('SELECT published_at FROM community_publication WHERE id = ?', [$restoredPublication]));
            self::assertSame('2026-07-27 10:00:00', $database->fetchOne('SELECT reacted_at FROM community_reaction WHERE publication_id = ?', [$restoredPublication]));

            $createCase = static function () use ($database, $authorId): int {
                $database->insert('community_moderation_case', ['target_type' => 'profile', 'target_id' => $authorId, 'member_id' => $authorId, 'opened_at' => date('Y-m-d H:i:s')]);

                return (int) $database->lastInsertId();
            };
            $permanentCase = $createCase();
            $moderation->decide($administrator, $permanentCase, Action::SuspendPermanent, null);
            $client->request('GET', '/community');
            self::assertResponseStatusCodeSame(404);
            $moderation->decide($administrator, $permanentCase, Action::LiftSuspension, null);
            $client->request('GET', '/community');
            self::assertResponseIsSuccessful();
            $moderation->decide($administrator, $createCase(), Action::RequireName, null);
            $client->request('GET', '/community');
            self::assertResponseStatusCodeSame(404);
            $page = $client->request('GET', '/profile/edit');
            $form = $page->filter('form[name="profile"]')->form();
            $client->submit($form, ['profile[displayName]' => 'Nouveau pseudonyme']);
            self::assertResponseRedirects('/dashboard');
            $client->request('GET', '/community');
            self::assertResponseIsSuccessful();
            $database->update('profile', ['avatar_filename' => 'example.png', 'google_avatar_url' => 'https://lh3.googleusercontent.com/example'], ['user_id' => $authorId]);
            $moderation->decide($administrator, $createCase(), Action::ResetAvatar, null);
            self::assertSame(['avatar_filename' => null, 'google_avatar_url' => null], $database->fetchAssociative('SELECT avatar_filename, google_avatar_url FROM profile WHERE user_id = ?', [$authorId]));

            $now = new \DateTimeImmutable();
            $moderation->clean($now->modify('+91 days'));
            self::assertFalse($database->fetchOne('SELECT id FROM community_moderation_case WHERE id = ?', [$profileCase]));
            self::assertNotFalse($database->fetchOne('SELECT id FROM community_moderation_case WHERE id = ?', [$caseId]));
            $client->loginUser($reporter);
            $page = $client->request('GET', $profileUrl);
            $client->submit($page->filter('.account-header')->selectButton('Confirmer le signalement')->form(['reason' => 'spam']));
            self::assertResponseStatusCodeSame(303);
            self::assertFalse($database->fetchOne("SELECT id FROM community_moderation_case WHERE target_type = 'profile' AND target_id = ? AND resolved_at IS NULL", [$authorId]));

            $stillPending = $createCase();
            $database->insert('community_report', [
                'case_id' => $stillPending, 'reporter_id' => $reporter->getId(), 'reason' => 'other', 'filed_at' => $now->format('Y-m-d H:i:s'),
            ]);
            $stillSuspended = $createCase();
            $moderation->decide($administrator, $stillSuspended, Action::SuspendPermanent, null);
            $moderation->clean($now->modify('+13 months'));
            self::assertFalse($database->fetchOne('SELECT id FROM community_moderation_case WHERE id = ?', [$caseId]));
            self::assertFalse($database->fetchOne('SELECT id FROM community_moderation_decision WHERE case_id = ?', [$permanentCase]));
            self::assertNotFalse($database->fetchOne('SELECT id FROM community_moderation_case WHERE id = ?', [$stillPending]));
            self::assertNotFalse($database->fetchOne('SELECT id FROM community_moderation_case WHERE id = ?', [$stillSuspended]));
            self::assertSame(1, (int) $database->fetchOne('SELECT community_suspension_permanent FROM app_user WHERE id = ?', [$authorId]));
            self::assertSame('moderated', $database->fetchOne('SELECT state FROM community_publication WHERE id = ?', [$publicationId]));
        } finally {
            foreach ($members as $member) {
                $database->delete('app_user', ['id' => $member->getId()]);
            }
        }
    }
}
