<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Indexe le parcours chronologique du fil communautaire.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_community_publication_chronology ON community_publication (state, published_at, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropIndexSQL('idx_community_publication_chronology', 'community_publication'));
    }
}
