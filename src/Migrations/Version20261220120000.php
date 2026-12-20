<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the administrator password hash in its own table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE administrator_password (id INTEGER NOT NULL, password_hash CLOB NOT NULL, PRIMARY KEY (id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE administrator_password');
    }
}
