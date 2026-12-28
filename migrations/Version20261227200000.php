<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les notifications communautaires et la file transactionnelle des e-mails.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE community_reaction_notice (
            publication_id INT NOT NULL, actor_id INT NOT NULL, reaction_type VARCHAR(12) NOT NULL, notified BOOLEAN NOT NULL,
            PRIMARY KEY (publication_id, actor_id, reaction_type),
            FOREIGN KEY (publication_id) REFERENCES community_publication(id) ON DELETE CASCADE,
            FOREIGN KEY (actor_id) REFERENCES app_user(id) ON DELETE CASCADE
        ) ENGINE=InnoDB');
        $this->addSql('CREATE TABLE community_notification (
            id INT AUTO_INCREMENT PRIMARY KEY, recipient_id INT NOT NULL, publication_id INT DEFAULT NULL, decision_id INT DEFAULT NULL,
            kind VARCHAR(32) NOT NULL, created_at DATETIME NOT NULL, read_at DATETIME DEFAULT NULL,
            UNIQUE KEY uniq_community_notice_group (recipient_id, publication_id),
            UNIQUE KEY uniq_community_notice_decision (decision_id, kind),
            KEY idx_community_notice_page (recipient_id, created_at, id), KEY idx_community_notice_cleanup (publication_id, created_at),
            FOREIGN KEY (recipient_id) REFERENCES app_user(id) ON DELETE CASCADE,
            FOREIGN KEY (publication_id) REFERENCES community_publication(id) ON DELETE CASCADE,
            FOREIGN KEY (decision_id) REFERENCES community_moderation_decision(id) ON DELETE CASCADE
        ) ENGINE=InnoDB');
        $this->addSql('CREATE TABLE community_mail_outbox (
            id INT AUTO_INCREMENT PRIMARY KEY, recipient_id INT NOT NULL, case_id INT DEFAULT NULL, decision_id INT DEFAULT NULL,
            kind VARCHAR(32) NOT NULL, retry_at DATETIME NOT NULL, attempts INT NOT NULL DEFAULT 0, sent_at DATETIME DEFAULT NULL,
            UNIQUE KEY uniq_community_mail_alert (recipient_id, case_id, kind),
            UNIQUE KEY uniq_community_mail_decision (recipient_id, decision_id, kind),
            KEY idx_community_mail_ready (sent_at, retry_at, id),
            FOREIGN KEY (recipient_id) REFERENCES app_user(id) ON DELETE CASCADE,
            FOREIGN KEY (case_id) REFERENCES community_moderation_case(id) ON DELETE CASCADE,
            FOREIGN KEY (decision_id) REFERENCES community_moderation_decision(id) ON DELETE CASCADE
        ) ENGINE=InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE community_mail_outbox');
        $this->addSql('DROP TABLE community_notification');
        $this->addSql('DROP TABLE community_reaction_notice');
    }
}
