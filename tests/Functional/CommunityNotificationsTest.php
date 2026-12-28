<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Community\CommunityModerationEvent;
use App\Community\CommunityPublicationType;
use App\Community\CommunityReactionType;
use App\Entity\Profile;
use App\Entity\Recipe;
use App\Entity\User;
use App\Service\Community\CommunityNotificationWriter;
use App\Service\Community\CommunityNotifications;
use App\Service\Community\CommunityPublicationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CommunityNotificationsTest extends WebTestCase
{
    public function testReactionInboxAndTransactionalModerationNotifications(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }
        $client = self::createClient();
        $client->disableReboot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $database = $manager->getConnection();
        $author = (new User())->setEmail('notice-'.bin2hex(random_bytes(6)).'@example.test')->setRoles(['ROLE_ADMIN']);
        $reactor = (new User())->setEmail('notice-'.bin2hex(random_bytes(6)).'@example.test');
        $profile = (new Profile())->setUser($author)->setDisplayName('Auteur')->setHeight(173)->setBiologicalGender('female')
            ->setBirthDate(new \DateTimeImmutable('2000-01-03'))->setStartingWeight(177)->setTargetWeight(147);
        $recipe = (new Recipe())->setProfile($profile)->setTitle('Recette de test');
        foreach ([$author, $reactor, $profile, $recipe] as $entity) {
            $manager->persist($entity);
        }
        $manager->flush();
        $authorId = (int) $author->getId();
        $reactorId = (int) $reactor->getId();

        try {
            $service = self::getContainer()->get(CommunityPublicationService::class);
            $inbox = self::getContainer()->get(CommunityNotifications::class);
            $writer = self::getContainer()->get(CommunityNotificationWriter::class);
            $publication = $service->confirmManual($author, CommunityPublicationType::Recipe, (string) $recipe->getId(), true);
            self::assertNotNull($publication);
            $publicationId = $publication->getId();
            $database->beginTransaction();
            $service->setReaction($reactor, $publication, CommunityReactionType::Thank, true);
            $database->rollBack();
            $manager->clear();
            $author = $manager->find(User::class, $authorId);
            $reactor = $manager->find(User::class, $reactorId);
            $publication = $manager->find(\App\Entity\CommunityPublication::class, $publicationId);
            self::assertNotNull($author);
            self::assertNotNull($reactor);
            self::assertNotNull($publication);
            self::assertSame(0, $inbox->unread($author));
            $service->setReaction($reactor, $publication, CommunityReactionType::Thank, true);
            $service->setReaction($reactor, $publication, CommunityReactionType::Encourage, true);
            self::assertSame(1, $inbox->unread($author));
            $reactionNotice = (int) $database->fetchOne('SELECT id FROM community_notification WHERE publication_id = ?', [$publicationId]);
            $inbox->markRead($author, $reactionNotice);
            $service->setReaction($reactor, $publication, CommunityReactionType::Thank, false);
            $service->setReaction($reactor, $publication, CommunityReactionType::Thank, true);
            self::assertSame(0, $inbox->unread($author));
            $database->update('app_user', ['community_reaction_notifications' => 0], ['id' => $authorId]);
            $service->setReaction($reactor, $publication, CommunityReactionType::Congratulate, true);
            self::assertSame(0, $inbox->unread($author));
            self::assertSame(1, (int) $database->fetchOne('SELECT COUNT(*) FROM community_notification WHERE publication_id = ?', [$publicationId]));
            $service->setReaction($reactor, $publication, CommunityReactionType::Congratulate, false);
            $database->insert('community_block', ['blocker_id' => $reactorId, 'blocked_id' => $authorId]);
            self::assertSame([], $inbox->page($author, 0)['items']);
            $database->delete('community_block', ['blocker_id' => $reactorId, 'blocked_id' => $authorId]);

            $date = date('Y-m-d H:i:s');
            $database->insert('community_moderation_case', ['member_id' => $authorId, 'target_type' => 'profile', 'target_id' => $authorId, 'opened_at' => $date]);
            $caseId = (int) $database->lastInsertId();
            $database->insert('community_moderation_decision', ['case_id' => $caseId, 'member_id' => $authorId, 'action' => 'suspend_permanent', 'decided_at' => $date]);
            $decisionId = (int) $database->lastInsertId();
            $alert = new CommunityModerationEvent('report_opened', $authorId, $caseId);
            $decision = new CommunityModerationEvent('sanction_applied', $authorId, $caseId, $decisionId);
            $database->beginTransaction();
            $writer->moderation($alert);
            $database->rollBack();
            self::assertSame(0, (int) $database->fetchOne('SELECT COUNT(*) FROM community_notification WHERE recipient_id = ? AND case_id IS NOT NULL', [$authorId]));
            $database->transactional(function () use ($writer, $alert, $decision): void {
                foreach ([$alert, $decision, $alert, $decision] as $event) {
                    $writer->moderation($event);
                }
            });
            self::assertSame(2, (int) $database->fetchOne('SELECT COUNT(*) FROM community_notification WHERE recipient_id = ? AND (case_id IS NOT NULL OR decision_id IS NOT NULL)', [$authorId]));
            self::assertFalse($database->createSchemaManager()->tablesExist(['community_mail_outbox']));

            $author->setRoles([]);
            self::assertNotContains('report_opened', array_column($inbox->page($author, 0)['items'], 'kind'));
            $inbox->markRead($author, null);
            self::assertNull($database->fetchOne('SELECT read_at FROM community_notification WHERE recipient_id = ? AND case_id = ?', [$authorId, $caseId]));
            $database->update('community_notification', ['read_at' => null], ['recipient_id' => $authorId, 'decision_id' => $decisionId]);
            $manager->refresh($author);
            $database->delete('community_notification', ['recipient_id' => $authorId, 'case_id' => $caseId]);
            $database->update('app_user', ['community_suspension_permanent' => 1, 'community_reaction_notifications' => 0], ['id' => $authorId]);
            $manager->refresh($author);
            self::assertSame(1, $inbox->unread($author));
            $database->update('app_user', ['community_show_unread_count' => 0], ['id' => $authorId]);
            $manager->refresh($author);
            self::assertSame(0, $inbox->unread($author));
            self::assertCount(1, $inbox->page($author, 0)['items']);
            $database->update('app_user', ['community_show_unread_count' => 1], ['id' => $authorId]);
            $manager->refresh($author);
            $client->loginUser($author);
            $crawler = $client->request('GET', '/notifications');
            self::assertResponseIsSuccessful();
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertSelectorTextContains('main', 'suspendu sans date de fin');
            self::assertSelectorNotExists('[data-notification-id="'.$reactionNotice.'"]');
            $client->submit($crawler->selectButton('Confirmer la suppression')->form());
            self::assertResponseStatusCodeSame(303);
            self::assertSame(0, (int) $database->fetchOne('SELECT COUNT(*) FROM community_notification WHERE publication_id = ?', [$publicationId]));
            self::assertSame(1, (int) $database->fetchOne('SELECT COUNT(*) FROM community_notification WHERE decision_id = ?', [$decisionId]));
            for ($index = 0; $index < 21; ++$index) {
                $database->insert('community_moderation_decision', ['case_id' => $caseId, 'member_id' => $authorId, 'action' => 'reset_avatar', 'decided_at' => $date]);
                $database->insert('community_notification', ['recipient_id' => $authorId, 'decision_id' => (int) $database->lastInsertId(),
                    'kind' => 'sanction_applied', 'created_at' => $date]);
            }
            $crawler = $client->request('GET', '/notifications');
            self::assertSelectorCount(20, '[data-notification-id]');
            $client->click($crawler->selectLink('Afficher plus de notifications')->link());
            self::assertSelectorCount(2, '[data-notification-id]');
            $inbox->markRead($author, null);
            self::assertSame(0, $inbox->unread($author));
            $database->insert('community_notification', ['recipient_id' => $authorId, 'publication_id' => $publicationId, 'kind' => 'reaction',
                'created_at' => (new \DateTimeImmutable('-91 days'))->format('Y-m-d H:i:s')]);
            self::getContainer()->get(\App\Service\Community\CommunityModeration::class)->clean(new \DateTimeImmutable());
            self::assertSame(0, (int) $database->fetchOne('SELECT COUNT(*) FROM community_notification WHERE publication_id = ?', [$publicationId]));
            self::assertSame(2, (int) $database->fetchOne('SELECT COUNT(*) FROM community_reaction WHERE publication_id = ?', [$publicationId]));
        } finally {
            $database->delete('app_user', ['id' => $authorId]);
            $database->delete('app_user', ['id' => $reactorId]);
        }
    }
}
