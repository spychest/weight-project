<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les préférences communautaires aux comptes existants et futurs.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user
            ADD community_enabled BOOLEAN NOT NULL DEFAULT TRUE,
            ADD community_never_suggest_sharing BOOLEAN NOT NULL DEFAULT TRUE,
            ADD community_auto_share_milestones BOOLEAN NOT NULL DEFAULT FALSE,
            ADD community_auto_share_final_goals BOOLEAN NOT NULL DEFAULT FALSE,
            ADD community_auto_share_achievements BOOLEAN NOT NULL DEFAULT FALSE,
            ADD community_reaction_notifications BOOLEAN NOT NULL DEFAULT TRUE,
            ADD community_show_unread_count BOOLEAN NOT NULL DEFAULT TRUE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user
            DROP COLUMN community_enabled,
            DROP COLUMN community_never_suggest_sharing,
            DROP COLUMN community_auto_share_milestones,
            DROP COLUMN community_auto_share_final_goals,
            DROP COLUMN community_auto_share_achievements,
            DROP COLUMN community_reaction_notifications,
            DROP COLUMN community_show_unread_count');
    }
}
