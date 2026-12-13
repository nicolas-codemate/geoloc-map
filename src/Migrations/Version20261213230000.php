<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move the manual closure of the maps to its own table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE map_manual_closure (map_name VARCHAR(255) NOT NULL, started_at DATETIME NOT NULL, reopens_at DATETIME DEFAULT NULL, PRIMARY KEY (map_name))');
        $this->addSql('INSERT INTO map_manual_closure (map_name, started_at, reopens_at) SELECT name, manual_closure_started_at, manual_closure_reopens_at FROM map_definition WHERE manual_closure_started_at IS NOT NULL');
        $this->addSql('CREATE TEMPORARY TABLE __temp__map_definition AS SELECT id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at, last_known_position_max_age, time_rules_version FROM map_definition');
        $this->addSql('DROP TABLE map_definition');
        $this->addSql('CREATE TABLE map_definition (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(255) NOT NULL, default_latitude DOUBLE PRECISION NOT NULL, default_longitude DOUBLE PRECISION NOT NULL, default_zoom_level INTEGER NOT NULL, refresh_interval INTEGER NOT NULL, custom_message CLOB DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, last_known_position_max_age INTEGER DEFAULT 600 NOT NULL, time_rules_version INTEGER DEFAULT 1 NOT NULL)');
        $this->addSql('INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at, last_known_position_max_age, time_rules_version) SELECT id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at, last_known_position_max_age, time_rules_version FROM __temp__map_definition');
        $this->addSql('DROP TABLE __temp__map_definition');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_7D4F6AD65E237E06 ON map_definition (name)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE map_definition ADD COLUMN manual_closure_started_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE map_definition ADD COLUMN manual_closure_reopens_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE map_definition SET manual_closure_started_at = (SELECT started_at FROM map_manual_closure WHERE map_manual_closure.map_name = map_definition.name), manual_closure_reopens_at = (SELECT reopens_at FROM map_manual_closure WHERE map_manual_closure.map_name = map_definition.name)');
        $this->addSql('DROP TABLE map_manual_closure');
    }
}
