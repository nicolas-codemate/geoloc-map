<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Give each geolocated object a source revision';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TEMPORARY TABLE __temp__geolocated_object_definition AS SELECT id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled, map_definition_id FROM geolocated_object_definition');
        $this->rememberHighestObjectIdEverGiven();
        $this->addSql('DROP TABLE geolocated_object_definition');
        $this->addSql('CREATE TABLE geolocated_object_definition (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, position INTEGER NOT NULL, name VARCHAR(255) NOT NULL, url CLOB DEFAULT NULL, query_parameters BLOB DEFAULT NULL, latitude_json_path VARCHAR(255) DEFAULT NULL, longitude_json_path VARCHAR(255) DEFAULT NULL, sandbox_enabled BOOLEAN NOT NULL, source_revision VARCHAR(32) NOT NULL, map_definition_id INTEGER NOT NULL, CONSTRAINT FK_C70DA0BC963453E3 FOREIGN KEY (map_definition_id) REFERENCES map_definition (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO geolocated_object_definition (id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled, source_revision, map_definition_id) SELECT id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled, lower(hex(randomblob(16))), map_definition_id FROM __temp__geolocated_object_definition');
        $this->restoreHighestObjectIdEverGiven();
        $this->addSql('DROP TABLE __temp__geolocated_object_definition');
        $this->addSql('CREATE INDEX IDX_C70DA0BC963453E3462CE4F5 ON geolocated_object_definition (map_definition_id, position)');
        $this->addSql('CREATE INDEX IDX_C70DA0BC963453E3 ON geolocated_object_definition (map_definition_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TEMPORARY TABLE __temp__geolocated_object_definition AS SELECT id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled, map_definition_id FROM geolocated_object_definition');
        $this->rememberHighestObjectIdEverGiven();
        $this->addSql('DROP TABLE geolocated_object_definition');
        $this->addSql('CREATE TABLE geolocated_object_definition (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, position INTEGER NOT NULL, name VARCHAR(255) NOT NULL, url CLOB DEFAULT NULL, query_parameters BLOB DEFAULT NULL, latitude_json_path VARCHAR(255) DEFAULT NULL, longitude_json_path VARCHAR(255) DEFAULT NULL, sandbox_enabled BOOLEAN NOT NULL, map_definition_id INTEGER NOT NULL, CONSTRAINT FK_C70DA0BC963453E3 FOREIGN KEY (map_definition_id) REFERENCES map_definition (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO geolocated_object_definition (id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled, map_definition_id) SELECT id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled, map_definition_id FROM __temp__geolocated_object_definition');
        $this->restoreHighestObjectIdEverGiven();
        $this->addSql('DROP TABLE __temp__geolocated_object_definition');
        $this->addSql('CREATE INDEX IDX_C70DA0BC963453E3462CE4F5 ON geolocated_object_definition (map_definition_id, position)');
        $this->addSql('CREATE INDEX IDX_C70DA0BC963453E3 ON geolocated_object_definition (map_definition_id)');
    }

    /**
     * DROP TABLE forgets the highest id ever given, and the next object would then receive the id of a deleted object.
     */
    private function rememberHighestObjectIdEverGiven(): void
    {
        $this->addSql("CREATE TEMPORARY TABLE __temp__geolocated_object_definition_sequence AS SELECT name, seq FROM sqlite_sequence WHERE name = 'geolocated_object_definition'");
    }

    private function restoreHighestObjectIdEverGiven(): void
    {
        $this->addSql('DELETE FROM sqlite_sequence WHERE name IN (SELECT name FROM __temp__geolocated_object_definition_sequence)');
        $this->addSql('INSERT INTO sqlite_sequence (name, seq) SELECT name, seq FROM __temp__geolocated_object_definition_sequence');
        $this->addSql('DROP TABLE __temp__geolocated_object_definition_sequence');
    }
}
