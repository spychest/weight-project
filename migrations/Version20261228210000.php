<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remplace la file des e-mails communautaires par des alertes internes liées aux dossiers.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE community_notification ADD case_id INT DEFAULT NULL,
            ADD UNIQUE INDEX uniq_community_notice_case (case_id, recipient_id),
            ADD CONSTRAINT fk_community_notice_case FOREIGN KEY (case_id) REFERENCES community_moderation_case(id) ON DELETE CASCADE');
        $this->addSql('DROP TABLE community_mail_outbox');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les e-mails communautaires supprimés ne peuvent pas être restaurés.');
    }
}
