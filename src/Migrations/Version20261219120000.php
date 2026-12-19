<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Make the position of a geolocated object unique within its map';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_C70DA0BC963453E3462CE4F5');
        $this->addSql('CREATE TEMPORARY TABLE __temp__geolocated_object_position AS SELECT id, ROW_NUMBER() OVER (PARTITION BY map_definition_id ORDER BY position, id) - 1 AS new_position FROM geolocated_object_definition');
        $this->addSql('UPDATE geolocated_object_definition SET position = (SELECT new_position FROM __temp__geolocated_object_position WHERE __temp__geolocated_object_position.id = geolocated_object_definition.id)');
        $this->addSql('DROP TABLE __temp__geolocated_object_position');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_C70DA0BC963453E3462CE4F5 ON geolocated_object_definition (map_definition_id, position)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_C70DA0BC963453E3462CE4F5');
        $this->addSql('CREATE INDEX IDX_C70DA0BC963453E3462CE4F5 ON geolocated_object_definition (map_definition_id, position)');
    }
}
