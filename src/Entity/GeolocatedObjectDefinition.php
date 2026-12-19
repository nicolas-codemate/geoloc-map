<?php

declare(strict_types=1);

namespace App\Entity;

use App\Service\ContentEncrypter;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Attribute\Encrypted;

#[ORM\Entity]
#[ORM\Table(name: 'geolocated_object_definition')]
#[ORM\UniqueConstraint(columns: ['map_definition_id', 'position'])]
class GeolocatedObjectDefinition
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: MapDefinition::class, inversedBy: 'geolocatedObjects')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private MapDefinition $mapDefinition;

    #[ORM\Column]
    private int $position;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $url;

    /** @var array<mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Encrypted(key: ContentEncrypter::KEY_IDENTIFIER)]
    private ?array $queryParameters;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $latitudeJsonPath;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $longitudeJsonPath;

    #[ORM\Column]
    private bool $sandboxEnabled;

    #[ORM\Column(length: 32)]
    private string $sourceRevision;

    /**
     * @param array<mixed>|null $queryParameters
     */
    public function __construct(
        MapDefinition $mapDefinition,
        int $position,
        string $name,
        ?string $url,
        ?array $queryParameters,
        ?string $latitudeJsonPath,
        ?string $longitudeJsonPath,
        bool $sandboxEnabled,
    ) {
        $this->mapDefinition = $mapDefinition;
        $this->position = $position;
        $this->name = $name;
        $this->url = $url;
        $this->queryParameters = $queryParameters;
        $this->latitudeJsonPath = $latitudeJsonPath;
        $this->longitudeJsonPath = $longitudeJsonPath;
        $this->sandboxEnabled = $sandboxEnabled;
        $this->sourceRevision = self::generateSourceRevision();
    }

    public static function positionAfter(?int $highestPosition): int
    {
        if (null === $highestPosition) {
            return 0;
        }

        return $highestPosition + 1;
    }

    /**
     * @param array<mixed>|null $queryParameters
     */
    public function updateSource(
        string $name,
        ?string $url,
        ?array $queryParameters,
        ?string $latitudeJsonPath,
        ?string $longitudeJsonPath,
        bool $sandboxEnabled,
    ): void {
        $sourceChanged = self::describeSource($this->url, $this->queryParameters, $this->latitudeJsonPath, $this->longitudeJsonPath, $this->sandboxEnabled)
            !== self::describeSource($url, $queryParameters, $latitudeJsonPath, $longitudeJsonPath, $sandboxEnabled);

        if ($sourceChanged) {
            $this->sourceRevision = self::generateSourceRevision();
        }

        $this->name = $name;
        $this->url = $url;
        $this->queryParameters = $queryParameters;
        $this->latitudeJsonPath = $latitudeJsonPath;
        $this->longitudeJsonPath = $longitudeJsonPath;
        $this->sandboxEnabled = $sandboxEnabled;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMapDefinition(): MapDefinition
    {
        return $this->mapDefinition;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    /**
     * @return array<mixed>|null
     */
    public function getQueryParameters(): ?array
    {
        return $this->queryParameters;
    }

    public function getLatitudeJsonPath(): ?string
    {
        return $this->latitudeJsonPath;
    }

    public function getLongitudeJsonPath(): ?string
    {
        return $this->longitudeJsonPath;
    }

    public function isSandboxEnabled(): bool
    {
        return $this->sandboxEnabled;
    }

    public function getSourceRevision(): string
    {
        return $this->sourceRevision;
    }

    private static function generateSourceRevision(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * An import may store an empty text or list where the form stores no value: both describe the same source.
     *
     * @param array<mixed>|null $queryParameters
     *
     * @return list<mixed>
     */
    private static function describeSource(
        ?string $url,
        ?array $queryParameters,
        ?string $latitudeJsonPath,
        ?string $longitudeJsonPath,
        bool $sandboxEnabled,
    ): array {
        return [
            '' === $url ? null : $url,
            [] === $queryParameters ? null : $queryParameters,
            '' === $latitudeJsonPath ? null : $latitudeJsonPath,
            '' === $longitudeJsonPath ? null : $longitudeJsonPath,
            $sandboxEnabled,
        ];
    }
}
