<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Round the default coordinates of the maps to 7 decimal places';
    }

    public function up(Schema $schema): void
    {
        // The table does not exist yet during a dry run on an empty base.
        if (!$this->connection->createSchemaManager()->tablesExist(['map_definition'])) {
            return;
        }

        $rows = $this->connection->fetchAllAssociative('SELECT id, default_latitude, default_longitude FROM map_definition');

        foreach ($rows as $row) {
            $storedLatitude = (float) $row['default_latitude'];
            $storedLongitude = (float) $row['default_longitude'];
            $roundedLatitude = $this->roundCoordinate($storedLatitude);
            $roundedLongitude = $this->roundCoordinate($storedLongitude);

            if ($roundedLatitude === $storedLatitude && $roundedLongitude === $storedLongitude) {
                continue;
            }

            $this->addSql(
                'UPDATE map_definition SET default_latitude = ?, default_longitude = ? WHERE id = ?',
                [(string) $roundedLatitude, (string) $roundedLongitude, (int) $row['id']],
                [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The coordinates before rounding are not kept.');
    }

    private function roundCoordinate(float $coordinate): float
    {
        $roundedCoordinate = round($coordinate, 7);

        // SQLite reads -0.0 back as 0.0.
        return 0.0 === $roundedCoordinate ? 0.0 : $roundedCoordinate;
    }
}
