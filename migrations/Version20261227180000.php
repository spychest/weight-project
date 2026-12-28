<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les relations de blocage communautaire.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $blocks = Table::editor()->setUnquotedName('community_block')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('blocker_id')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('blocked_id')->setTypeName(Types::INTEGER)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->addIndex(Index::editor()->setUnquotedName('uniq_community_block_members')->setType(IndexType::UNIQUE)
                ->setUnquotedColumnNames('blocker_id', 'blocked_id'))
            ->addIndex(Index::editor()->setUnquotedName('idx_community_block_blocked')->setUnquotedColumnNames('blocked_id', 'blocker_id'))
            ->addForeignKeyConstraint($this->accountForeignKey('blocker_id'))
            ->addForeignKeyConstraint($this->accountForeignKey('blocked_id'))
            ->create();
        foreach ($this->platform->getCreateTablesSQL([$blocks]) as $sql) {
            $this->addSql($sql);
        }
        $this->addSql('ALTER TABLE community_block ADD CONSTRAINT chk_community_block_distinct CHECK (blocker_id <> blocked_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('community_block'));
    }

    private function accountForeignKey(string $column): ForeignKeyConstraint
    {
        return ForeignKeyConstraint::editor()->setUnquotedName('fk_community_block_'.$column)
            ->setUnquotedReferencingColumnNames($column)->setUnquotedReferencedTableName('app_user')
            ->setUnquotedReferencedColumnNames('id')->setOnDeleteAction(ReferentialAction::CASCADE)->create();
    }
}
