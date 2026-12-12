<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute la progression privée du guide Mes premiers pas.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE discovery_guide (user_id INT NOT NULL PRIMARY KEY, hidden TINYINT(1) NOT NULL DEFAULT 0, finished_at DATETIME DEFAULT NULL, accessible_stage SMALLINT NOT NULL DEFAULT 1, ignored JSON NOT NULL, evidence JSON NOT NULL, initialized TINYINT(1) NOT NULL DEFAULT 0, FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE) ENGINE=InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE discovery_guide');
    }
}
