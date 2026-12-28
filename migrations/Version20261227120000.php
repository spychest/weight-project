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

final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les publications et les réactions communautaires.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $publications = Table::editor()->setUnquotedName('community_publication')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('author_id')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('type')->setTypeName(Types::STRING)->setLength(12)->create(),
                Column::editor()->setUnquotedName('source_key')->setTypeName(Types::STRING)->setLength(40)->create(),
                Column::editor()->setUnquotedName('state')->setTypeName(Types::STRING)->setLength(12)->create(),
                Column::editor()->setUnquotedName('published_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->addIndex(Index::editor()->setUnquotedName('uniq_community_publication_source')->setType(IndexType::UNIQUE)
                ->setUnquotedColumnNames('author_id', 'type', 'source_key'))
            ->addIndex(Index::editor()->setUnquotedName('idx_community_publication_feed')->setUnquotedColumnNames('state', 'id'))
            ->addForeignKeyConstraint($this->cascade('fk_community_publication_author', 'author_id', 'app_user'))
            ->create();

        $reactions = Table::editor()->setUnquotedName('community_reaction')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('publication_id')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('user_id')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('type')->setTypeName(Types::STRING)->setLength(12)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->addIndex(Index::editor()->setUnquotedName('uniq_community_reaction_type')->setType(IndexType::UNIQUE)
                ->setUnquotedColumnNames('publication_id', 'user_id', 'type'))
            ->addIndex(Index::editor()->setUnquotedName('idx_community_reaction_user')->setUnquotedColumnNames('user_id'))
            ->addForeignKeyConstraint($this->cascade('fk_community_reaction_publication', 'publication_id', 'community_publication'))
            ->addForeignKeyConstraint($this->cascade('fk_community_reaction_user', 'user_id', 'app_user'))
            ->create();

        foreach ($this->platform->getCreateTablesSQL([$publications, $reactions]) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('community_reaction'));
        $this->addSql($this->platform->getDropTableSQL('community_publication'));
    }

    private function cascade(string $name, string $column, string $target): ForeignKeyConstraint
    {
        return ForeignKeyConstraint::editor()->setUnquotedName($name)
            ->setUnquotedReferencingColumnNames($column)->setUnquotedReferencedTableName($target)
            ->setUnquotedReferencedColumnNames('id')->setOnDeleteAction(ReferentialAction::CASCADE)->create();
    }
}
