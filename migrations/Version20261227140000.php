<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute une identité et un historique privés aux objectifs de poids.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE weight_goal_history (
            id VARCHAR(36) NOT NULL, owner_id INT NOT NULL, milestone_id INT DEFAULT NULL,
            intermediate BOOLEAN NOT NULL, target_weight DOUBLE PRECISION NOT NULL, direction INT NOT NULL,
            eligible_from DATETIME DEFAULT NULL, achieved_at DATETIME DEFAULT NULL, was_achieved BOOLEAN NOT NULL,
            is_current BOOLEAN NOT NULL, shareable BOOLEAN DEFAULT TRUE NOT NULL,
            PRIMARY KEY (id), UNIQUE INDEX uniq_weight_goal_milestone (milestone_id),
            INDEX idx_weight_goal_owner_current (owner_id, is_current),
            FOREIGN KEY (owner_id) REFERENCES app_user (id) ON DELETE CASCADE,
            FOREIGN KEY (milestone_id) REFERENCES milestone (id) ON DELETE SET NULL
        ) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql("INSERT INTO weight_goal_history
            (id, owner_id, milestone_id, intermediate, target_weight, direction, achieved_at, was_achieved, is_current)
            SELECT UUID(), profile.user_id, milestone.id, TRUE, milestone.target_value, -1,
                milestone.achieved_at, milestone.achieved_at IS NOT NULL, TRUE
            FROM milestone JOIN profile ON profile.id = milestone.profile_id
            WHERE profile.user_id IS NOT NULL AND UPPER(TRIM(milestone.type)) IN ('WEIGHT', 'POIDS')");
        $this->addSql('INSERT INTO weight_goal_history
            (id, owner_id, intermediate, target_weight, direction, eligible_from, was_achieved, is_current)
            SELECT UUID(), profile.user_id, FALSE, profile.target_weight, SIGN(profile.target_weight - profile.starting_weight),
                CURRENT_TIMESTAMP, FALSE, TRUE
            FROM profile WHERE profile.user_id IS NOT NULL AND profile.target_weight IS NOT NULL AND profile.starting_weight IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE weight_goal_history');
    }
}
