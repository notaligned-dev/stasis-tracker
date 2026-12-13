<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Save personal task field visibility and order by project and view';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE project_view_field_display (
                project_id INT NOT NULL REFERENCES project (id) ON DELETE CASCADE,
                account_id INT NOT NULL REFERENCES app_user (id) ON DELETE CASCADE,
                view_kind VARCHAR(5) NOT NULL CHECK (view_kind IN ('board', 'list')),
                field_keys JSONB NOT NULL CHECK (jsonb_typeof(field_keys) = 'array'),
                PRIMARY KEY (account_id, project_id, view_kind)
            )
            SQL);
        $this->addSql('CREATE INDEX project_view_field_display_project_idx ON project_view_field_display (project_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE project_view_field_display');
    }
}
