<?php

declare(strict_types=1);

namespace App\Tests\Support;

trait DeliveryVanMapTrait
{
    /**
     * @return array<string, mixed>
     */
    private function buildDeliveryVanMap(string $secretApiKey, string $mapName = 'delivery_van'): array
    {
        return [
            'mapName' => $mapName,
            'objects' => [
                ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => $secretApiKey], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
            ],
        ];
    }

    /**
     * For a test case that uses TemporarySqliteDatabaseTrait.
     */
    private function storeDeliveryVanMap(string $secretApiKey, string $mapName = 'delivery_van'): void
    {
        $this->storeMapConfigurations([$this->buildDeliveryVanMap($secretApiKey, $mapName)]);
    }
}
