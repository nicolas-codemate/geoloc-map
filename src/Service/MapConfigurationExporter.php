<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\UnreadableConfigurationExportException;
use App\Model\StoredMapPivot;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

final readonly class MapConfigurationExporter
{
    private const int JSON_ENCODING_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public function __construct(
        private StoredMapPivotReader $storedMapPivotReader,
        private ClockInterface $clock,
        private Connection $connection,
    ) {
    }

    /**
     * Refuses the whole export when one object cannot be decrypted: a file missing that object would replace it with nothing on the next import.
     *
     * @throws UnreadableConfigurationExportException
     */
    public function exportAsJson(): string
    {
        // One transaction reads one state of the base: an import committed during the export cannot mix two configurations.
        return $this->connection->transactional(fn(): string => $this->buildConfigurationJson());
    }

    public function buildExportFileName(): string
    {
        return sprintf('geoloc-map-configuration-%s.json', $this->clock->now()->format('Ymd-His'));
    }

    /**
     * @throws UnreadableConfigurationExportException
     */
    private function buildConfigurationJson(): string
    {
        $pivotMapConfigurations = [];
        $unreadableObjectLabels = [];

        foreach ($this->storedMapPivotReader->readAll() as $storedMapPivot) {
            foreach ($storedMapPivot->unreadableGeolocatedObjects as $unreadableGeolocatedObject) {
                $unreadableObjectLabels[] = StoredMapPivot::formatUnreadableObjectLabel($storedMapPivot->mapName, $unreadableGeolocatedObject->name);
            }

            $pivotMapConfigurations[] = $storedMapPivot->pivotMapConfiguration;
        }

        if ([] !== $unreadableObjectLabels) {
            throw new UnreadableConfigurationExportException($unreadableObjectLabels);
        }

        return json_encode($pivotMapConfigurations, self::JSON_ENCODING_FLAGS) . "\n";
    }
}
