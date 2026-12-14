<?php

declare(strict_types=1);

namespace App\Model;

final readonly class GeolocatedObjectDefinitionArguments
{
    private const string HTTP_METHOD = 'GET';

    /**
     * @param array<string, mixed> $queryParams
     */
    private function __construct(
        private string $name,
        private string $url,
        private array $queryParams,
        private string $latitudeJsonPath,
        private string $longitudeJsonPath,
        private bool $sandbox,
    ) {
    }

    /**
     * A sandbox object may hold no URL, no query parameters and no JSON paths.
     *
     * @param array<string, mixed> $normalizedPivotObject an object kept by the tolerant reading
     */
    public static function fromNormalizedPivotObject(array $normalizedPivotObject): self
    {
        return new self(
            name: $normalizedPivotObject['name'],
            url: $normalizedPivotObject['url'] ?? '',
            queryParams: $normalizedPivotObject['query_params'] ?? [],
            latitudeJsonPath: $normalizedPivotObject['latitude_json_path'] ?? '',
            longitudeJsonPath: $normalizedPivotObject['longitude_json_path'] ?? '',
            sandbox: $normalizedPivotObject['enable_sandbox'] ?? false,
        );
    }

    /**
     * @param array<string, mixed> $queryParameters
     */
    public static function forSourceTest(
        ?string $objectName,
        string $url,
        array $queryParameters,
        string $latitudeJsonPath,
        string $longitudeJsonPath,
    ): self {
        return new self(
            name: $objectName ?? '',
            url: $url,
            queryParams: $queryParameters,
            latitudeJsonPath: $latitudeJsonPath,
            longitudeJsonPath: $longitudeJsonPath,
            sandbox: false,
        );
    }

    /**
     * The keys and their order are part of the definition fingerprint: changing them changes every fingerprint.
     *
     * @return array{
     *     name: string,
     *     url: string,
     *     method: string,
     *     queryParams: array<string, mixed>,
     *     latitudeJsonPath: string,
     *     longitudeJsonPath: string,
     *     sandbox: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'url' => $this->url,
            'method' => self::HTTP_METHOD,
            'queryParams' => $this->queryParams,
            'latitudeJsonPath' => $this->latitudeJsonPath,
            'longitudeJsonPath' => $this->longitudeJsonPath,
            'sandbox' => $this->sandbox,
        ];
    }
}
