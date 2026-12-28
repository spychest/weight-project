<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CommunityAccountDeletionTest extends WebTestCase
{
    public function testDeletionRemovesContributionsAndUnusedMail(): void
    {
        if (($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN')) !== '_community_lot01') {
            self::markTestSkipped('Ce test nécessite la base communautaire MariaDB dédiée.');
        }
        $client = self::createClient();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $database = $manager->getConnection();
        $member = (new User())->setEmail('delete-'.bin2hex(random_bytes(6)).'@example.test');
        $other = (new User())->setEmail('remain-'.bin2hex(random_bytes(6)).'@example.test');
        $manager->persist($member);
        $manager->persist($other);
        $manager->flush();
        $memberId = $member->getId();
        $otherId = $other->getId();
        $now = date('Y-m-d H:i:s');
        try {
            $database->insert('community_block', ['blocker_id' => $memberId, 'blocked_id' => $otherId]);
            $database->insert('community_block', ['blocker_id' => $otherId, 'blocked_id' => $memberId]);
            $database->insert('community_publication', ['author_id' => $memberId, 'type' => 'recipe', 'source_key' => '1', 'state' => 'moderated']);
            $retiredPublication = (int) $database->lastInsertId();
            $database->insert('community_publication', ['author_id' => $otherId, 'type' => 'recipe', 'source_key' => '2', 'state' => 'visible', 'published_at' => $now]);
            $otherPublication = (int) $database->lastInsertId();
            $database->insert('community_reaction', ['publication_id' => $otherPublication, 'user_id' => $memberId, 'type' => 'thank']);
            $database->insert('community_reaction_notice', ['publication_id' => $otherPublication, 'actor_id' => $memberId, 'reaction_type' => 'thank', 'notified' => 1]);
            $database->insert('community_notification', ['recipient_id' => $otherId, 'publication_id' => $otherPublication, 'kind' => 'reaction', 'created_at' => $now]);
            $database->insert('community_moderation_case', ['member_id' => $otherId, 'target_type' => 'profile', 'target_id' => $otherId, 'opened_at' => $now]);
            $caseId = (int) $database->lastInsertId();
            $database->insert('community_report', ['case_id' => $caseId, 'reporter_id' => $memberId, 'reason' => 'other', 'filed_at' => $now]);
            $database->insert('community_report_uniqueness', ['reporter_id' => $memberId, 'member_id' => $otherId, 'target_type' => 'profile', 'target_id' => $otherId]);
            $database->insert('community_notification', ['recipient_id' => $otherId, 'case_id' => $caseId, 'kind' => 'report_opened', 'created_at' => $now]);
            $database->insert('community_moderation_decision', ['member_id' => $otherId, 'administrator_id' => $memberId,
                'action' => 'suspend_permanent', 'decided_at' => $now]);
            $otherDecision = (int) $database->lastInsertId();
            $database->insert('community_moderation_decision', ['member_id' => $memberId, 'administrator_id' => $otherId,
                'action' => 'reset_avatar', 'decided_at' => $now]);
            $memberDecision = (int) $database->lastInsertId();
            $database->insert('community_notification', ['recipient_id' => $memberId, 'decision_id' => $memberDecision, 'kind' => 'sanction_applied', 'created_at' => $now]);

            $client->loginUser($member);
            $page = $client->request('GET', '/account?delete=1');
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertSelectorExists('meta[name="turbo-cache-control"][content="no-cache"]');
            self::assertSelectorExists('meta[name="turbo-visit-control"][content="reload"]');
            $client->submit($page->filter('#account-delete-dialog form')->form(['delete_account[confirmDeletion]' => '1']));
            self::assertResponseRedirects('/');
            foreach ([
                ['app_user', 'id', $memberId], ['community_publication', 'id', $retiredPublication],
                ['community_reaction', 'user_id', $memberId], ['community_reaction_notice', 'actor_id', $memberId],
                ['community_block', 'blocker_id', $memberId], ['community_block', 'blocked_id', $memberId],
                ['community_notification', 'recipient_id', $memberId], ['community_notification', 'publication_id', $otherPublication],
                ['community_report_uniqueness', 'reporter_id', $memberId], ['community_moderation_case', 'id', $caseId],
                ['community_notification', 'case_id', $caseId], ['community_moderation_decision', 'id', $memberDecision],
            ] as [$table, $column, $id]) {
                self::assertFalse($database->fetchOne("SELECT 1 FROM $table WHERE $column = ?", [$id]), $table.'.'.$column);
            }
            self::assertSame(['administrator_id' => null, 'action' => 'suspend_permanent'],
                $database->fetchAssociative('SELECT administrator_id, action FROM community_moderation_decision WHERE id = ?', [$otherDecision]));
            $client->request('GET', '/community/publications/'.$otherPublication);
            self::assertResponseRedirects('/login');
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        } finally {
            $database->delete('app_user', ['id' => $memberId]);
            $database->delete('app_user', ['id' => $otherId]);
        }
    }
}
