<?php

declare(strict_types=1);

namespace App\Service\Community;

use App\Community\CommunityModerationEvent;
use App\Community\CommunityReactionType;
use App\Entity\CommunityPublication;
use App\Entity\User;
use Doctrine\DBAL\Connection;

final readonly class CommunityNotificationWriter
{
    public function __construct(private Connection $database, private CommunityAccessPolicy $access)
    {
    }

    public function reaction(User $actor, CommunityPublication $publication, CommunityReactionType $reaction): void
    {
        $this->requireTransaction();
        $author = $publication->getAuthor();
        $enabled = $this->access->canReceiveReactionNotifications($author);
        $identity = ['publication_id' => $publication->getId(), 'actor_id' => $actor->getId(), 'reaction_type' => $reaction->value];
        if ($this->database->fetchOne(
            'SELECT 1 FROM community_reaction_notice WHERE publication_id = ? AND actor_id = ? AND reaction_type = ? FOR UPDATE',
            array_values($identity),
        ) !== false) {
            return;
        }
        $this->database->insert('community_reaction_notice', $identity + ['notified' => (int) $enabled]);
        if (!$enabled) {
            return;
        }
        $date = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->database->executeStatement(
            "INSERT INTO community_notification (recipient_id, publication_id, kind, created_at) VALUES (?, ?, 'reaction', ?)
            ON DUPLICATE KEY UPDATE created_at = VALUES(created_at), read_at = NULL",
            [$author->getId(), $publication->getId(), $date],
        );
    }

    public function moderation(CommunityModerationEvent $event): void
    {
        $this->requireTransaction();
        $date = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        if ($event->type === 'report_opened') {
            $this->database->executeStatement(
                "INSERT INTO community_mail_outbox (recipient_id, case_id, kind, retry_at)
                SELECT id, ?, 'report_opened', ? FROM app_user
                WHERE suspended_at IS NULL AND JSON_CONTAINS(roles, JSON_QUOTE('ROLE_ADMIN'))
                ON DUPLICATE KEY UPDATE kind = kind",
                [$event->caseId, $date],
            );

            return;
        }
        if ($event->decisionId === null) {
            throw new \LogicException('Une décision doit être associée à la notification.');
        }
        $this->database->executeStatement(
            'INSERT INTO community_notification (recipient_id, decision_id, kind, created_at) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE kind = kind',
            [$event->memberId, $event->decisionId, $event->type, $date],
        );
        $this->database->executeStatement(
            'INSERT INTO community_mail_outbox (recipient_id, decision_id, kind, retry_at) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE kind = kind',
            [$event->memberId, $event->decisionId, $event->type, $date],
        );
    }

    private function requireTransaction(): void
    {
        if (!$this->database->isTransactionActive()) {
            throw new \LogicException('La notification doit rejoindre la transaction métier.');
        }
    }
}
