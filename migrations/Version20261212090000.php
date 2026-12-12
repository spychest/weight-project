<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les compteurs, les déblocages privés et le mode des succès.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE app_user ADD achievement_mode VARCHAR(12) DEFAULT 'enabled' NOT NULL");
        $this->addSql('CREATE TABLE achievement_progress (user_id INT NOT NULL, condition_key VARCHAR(40) NOT NULL, progress_count INT NOT NULL, PRIMARY KEY (user_id, condition_key), FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE) ENGINE=InnoDB');
        $this->addSql('CREATE TABLE achievement_unlock (user_id INT NOT NULL, achievement_id VARCHAR(40) NOT NULL, unlocked_at DATETIME NOT NULL, pending_toast TINYINT(1) NOT NULL, PRIMARY KEY (user_id, achievement_id), FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE) ENGINE=InnoDB');
        $this->addSql('CREATE TABLE achievement_action (user_id INT NOT NULL, condition_key VARCHAR(40) NOT NULL, action_key VARCHAR(64) NOT NULL, PRIMARY KEY (user_id, condition_key, action_key), FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE) ENGINE=InnoDB');
        $this->addSql('CREATE TABLE achievement_submission (user_id INT NOT NULL, condition_key VARCHAR(40) NOT NULL, submission_key CHAR(32) NOT NULL, action_id INT NOT NULL, PRIMARY KEY (user_id, condition_key, submission_key), FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE) ENGINE=InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE achievement_unlock');
        $this->addSql('DROP TABLE achievement_action');
        $this->addSql('DROP TABLE achievement_submission');
        $this->addSql('DROP TABLE achievement_progress');
        $this->addSql('ALTER TABLE app_user DROP achievement_mode');
    }
}
