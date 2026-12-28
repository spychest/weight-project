<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les dossiers de signalement et les décisions de modération communautaire.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD community_google_avatar_reset BOOLEAN DEFAULT FALSE NOT NULL,
            ADD community_name_change_required BOOLEAN DEFAULT FALSE NOT NULL,
            ADD community_suspension_permanent BOOLEAN DEFAULT FALSE NOT NULL, ADD community_suspended_until DATETIME DEFAULT NULL');
        $this->addSql('CREATE TABLE community_moderation_case (
            id INT AUTO_INCREMENT NOT NULL, member_id INT NOT NULL, target_type VARCHAR(12) NOT NULL,
            target_id INT NOT NULL, opened_at DATETIME NOT NULL, resolved_at DATETIME DEFAULT NULL,
            resolution_id INT DEFAULT NULL, purge_at DATETIME DEFAULT NULL,
            INDEX idx_community_case_target (target_type, target_id, resolved_at),
            INDEX idx_community_case_queue (resolved_at, id), INDEX idx_community_case_purge (purge_at),
            PRIMARY KEY(id), CONSTRAINT fk_community_case_member FOREIGN KEY (member_id) REFERENCES app_user (id) ON DELETE CASCADE
        ) ENGINE=InnoDB');
        $this->addSql('CREATE TABLE community_report (
            id INT AUTO_INCREMENT NOT NULL, case_id INT NOT NULL, reporter_id INT NOT NULL,
            reason VARCHAR(24) NOT NULL, filed_at DATETIME NOT NULL,
            INDEX idx_community_report_case (case_id),
            PRIMARY KEY(id), CONSTRAINT fk_community_report_case FOREIGN KEY (case_id) REFERENCES community_moderation_case (id) ON DELETE CASCADE,
            CONSTRAINT fk_community_report_reporter FOREIGN KEY (reporter_id) REFERENCES app_user (id) ON DELETE CASCADE
        ) ENGINE=InnoDB');
        $this->addSql('CREATE TABLE community_report_uniqueness (
            reporter_id INT NOT NULL, member_id INT NOT NULL, target_type VARCHAR(12) NOT NULL, target_id INT NOT NULL,
            PRIMARY KEY (reporter_id, target_type, target_id), INDEX idx_community_unique_target (target_type, target_id),
            CONSTRAINT fk_community_unique_reporter FOREIGN KEY (reporter_id) REFERENCES app_user (id) ON DELETE CASCADE,
            CONSTRAINT fk_community_unique_member FOREIGN KEY (member_id) REFERENCES app_user (id) ON DELETE CASCADE
        ) ENGINE=InnoDB');
        $this->addSql('CREATE TABLE community_moderation_decision (
            id INT AUTO_INCREMENT NOT NULL, member_id INT NOT NULL, administrator_id INT DEFAULT NULL, case_id INT DEFAULT NULL,
            action VARCHAR(24) NOT NULL, decided_at DATETIME NOT NULL, ends_at DATETIME DEFAULT NULL, ended_at DATETIME DEFAULT NULL,
            name_fingerprint VARCHAR(64) DEFAULT NULL, purge_at DATETIME DEFAULT NULL,
            INDEX idx_community_decision_access (member_id, action, ended_at, ends_at),
            INDEX idx_community_decision_expiry (action, ended_at, ends_at), INDEX idx_community_decision_purge (purge_at),
            PRIMARY KEY(id), CONSTRAINT fk_community_decision_member FOREIGN KEY (member_id) REFERENCES app_user (id) ON DELETE CASCADE,
            CONSTRAINT fk_community_decision_admin FOREIGN KEY (administrator_id) REFERENCES app_user (id) ON DELETE SET NULL,
            CONSTRAINT fk_community_decision_case FOREIGN KEY (case_id) REFERENCES community_moderation_case (id) ON DELETE SET NULL
        ) ENGINE=InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE community_moderation_decision');
        $this->addSql('DROP TABLE community_report');
        $this->addSql('DROP TABLE community_report_uniqueness');
        $this->addSql('DROP TABLE community_moderation_case');
        $this->addSql('ALTER TABLE app_user DROP community_google_avatar_reset, DROP community_name_change_required,
            DROP community_suspension_permanent, DROP community_suspended_until');
    }
}
