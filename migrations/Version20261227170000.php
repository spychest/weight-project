<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Date les nouvelles réactions communautaires et indexe la pagination des participants.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE community_reaction ADD reacted_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_community_reaction_details ON community_reaction (publication_id, type, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropIndexSQL('idx_community_reaction_details', 'community_reaction'));
        $this->addSql('ALTER TABLE community_reaction DROP COLUMN reacted_at');
    }
}
