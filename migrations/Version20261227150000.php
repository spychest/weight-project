<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Distingue les sollicitations de partage des notifications privées de succès.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE achievement_unlock ADD pending_share_suggestion BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE achievement_unlock DROP COLUMN pending_share_suggestion');
    }
}
