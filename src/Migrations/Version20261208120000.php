<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Model\Coordinates;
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
        foreach ($this->fetchDefaultCoordinatesByMapId() as $mapId => $storedCoordinates) {
            $storedLatitude = (float) $storedCoordinates['default_latitude'];
            $storedLongitude = (float) $storedCoordinates['default_longitude'];
            $roundedLatitude = Coordinates::roundDefaultCoordinate($storedLatitude);
            $roundedLongitude = Coordinates::roundDefaultCoordinate($storedLongitude);

            if ($roundedLatitude === $storedLatitude && $roundedLongitude === $storedLongitude) {
                continue;
            }

            $this->addSql(
                'UPDATE map_definition SET default_latitude = ?, default_longitude = ? WHERE id = ?',
                [(string) $roundedLatitude, (string) $roundedLongitude, $mapId],
                [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
            );
        }
    }

    public function down(Schema $schema): void
    {
    }

    /**
     * @return array<int, array{default_latitude: float|string, default_longitude: float|string}>
     */
    private function fetchDefaultCoordinatesByMapId(): array
    {
        // The table does not exist yet during a dry run on an empty base.
        if (!$this->connection->createSchemaManager()->tablesExist(['map_definition'])) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative('SELECT id, default_latitude, default_longitude FROM map_definition');

        $defaultCoordinatesByMapId = [];
        foreach ($rows as $row) {
            $defaultCoordinatesByMapId[(int) $row['id']] = [
                'default_latitude' => $row['default_latitude'],
                'default_longitude' => $row['default_longitude'],
            ];
        }

        return $defaultCoordinatesByMapId;
    }
}
