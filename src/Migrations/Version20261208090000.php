<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the time rules version of a map and make the position of a time rule unique within its map';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE map_definition ADD COLUMN time_rules_version INTEGER DEFAULT 1 NOT NULL');

        $this->addSql('DROP INDEX IDX_6AFF9F8E963453E3462CE4F5');
        $this->addSql('CREATE TEMPORARY TABLE __temp__time_rule_position AS SELECT id, ROW_NUMBER() OVER (PARTITION BY map_definition_id ORDER BY position, id) - 1 AS new_position FROM time_rule_definition');
        $this->addSql('UPDATE time_rule_definition SET position = (SELECT new_position FROM __temp__time_rule_position WHERE __temp__time_rule_position.id = time_rule_definition.id)');
        $this->addSql('DROP TABLE __temp__time_rule_position');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6AFF9F8E963453E3462CE4F5 ON time_rule_definition (map_definition_id, position)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_6AFF9F8E963453E3462CE4F5');
        $this->addSql('CREATE INDEX IDX_6AFF9F8E963453E3462CE4F5 ON time_rule_definition (map_definition_id, position)');

        $this->addSql('CREATE TEMPORARY TABLE __temp__map_definition AS SELECT id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at, last_known_position_max_age FROM map_definition');
        $this->addSql('DROP TABLE map_definition');
        $this->addSql('CREATE TABLE map_definition (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(255) NOT NULL, default_latitude DOUBLE PRECISION NOT NULL, default_longitude DOUBLE PRECISION NOT NULL, default_zoom_level INTEGER NOT NULL, refresh_interval INTEGER NOT NULL, custom_message CLOB DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, last_known_position_max_age INTEGER DEFAULT 600 NOT NULL)');
        $this->addSql('INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at, last_known_position_max_age) SELECT id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at, last_known_position_max_age FROM __temp__map_definition');
        $this->addSql('DROP TABLE __temp__map_definition');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_7D4F6AD65E237E06 ON map_definition (name)');
    }
}
