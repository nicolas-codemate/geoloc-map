<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206145957 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the map, time rule and geolocated object tables';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE geolocated_object_definition (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, position INTEGER NOT NULL, name VARCHAR(255) NOT NULL, url CLOB DEFAULT NULL, query_parameters CLOB DEFAULT NULL, latitude_json_path VARCHAR(255) DEFAULT NULL, longitude_json_path VARCHAR(255) DEFAULT NULL, sandbox_enabled BOOLEAN NOT NULL, map_definition_id INTEGER NOT NULL, CONSTRAINT FK_C70DA0BC963453E3 FOREIGN KEY (map_definition_id) REFERENCES map_definition (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_C70DA0BC963453E3462CE4F5 ON geolocated_object_definition (map_definition_id, position)');
        $this->addSql('CREATE INDEX IDX_C70DA0BC963453E3 ON geolocated_object_definition (map_definition_id)');
        $this->addSql('CREATE TABLE map_definition (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(255) NOT NULL, default_latitude DOUBLE PRECISION NOT NULL, default_longitude DOUBLE PRECISION NOT NULL, default_zoom_level INTEGER NOT NULL, refresh_interval INTEGER NOT NULL, custom_message CLOB DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_7D4F6AD65E237E06 ON map_definition (name)');
        $this->addSql('CREATE TABLE time_rule_definition (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, position INTEGER NOT NULL, days CLOB NOT NULL, mode VARCHAR(255) NOT NULL, time_slots CLOB NOT NULL, map_definition_id INTEGER NOT NULL, CONSTRAINT FK_6AFF9F8E963453E3 FOREIGN KEY (map_definition_id) REFERENCES map_definition (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_6AFF9F8E963453E3462CE4F5 ON time_rule_definition (map_definition_id, position)');
        $this->addSql('CREATE INDEX IDX_6AFF9F8E963453E3 ON time_rule_definition (map_definition_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE geolocated_object_definition');
        $this->addSql('DROP TABLE time_rule_definition');
        $this->addSql('DROP TABLE map_definition');
    }
}
