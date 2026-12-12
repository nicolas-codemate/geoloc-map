<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\TimeRuleMode;
use App\Model\Coordinates;
use App\Model\ManualClosure;
use App\Model\MapConfig;
use App\Repository\MapDefinitionRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use LogicException;
use SortDirection;

#[ORM\Entity(repositoryClass: MapDefinitionRepository::class)]
#[ORM\Table(name: 'map_definition')]
class MapDefinition
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255, unique: true)]
    private string $name;

    #[ORM\Column]
    private float $defaultLatitude;

    #[ORM\Column]
    private float $defaultLongitude;

    #[ORM\Column]
    private int $defaultZoomLevel;

    #[ORM\Column]
    private int $refreshInterval;

    #[ORM\Column(options: ['default' => MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE])]
    private int $lastKnownPositionMaxAge;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $customMessage;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    #[ORM\Column]
    private DateTimeImmutable $updatedAt;

    #[ORM\Column(options: ['default' => 1])]
    private int $timeRulesVersion = 1;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $manualClosureStartedAt = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $manualClosureReopensAt = null;

    /** @var Collection<int, TimeRuleDefinition> */
    #[ORM\OneToMany(targetEntity: TimeRuleDefinition::class, mappedBy: 'mapDefinition', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => SortDirection::Ascending])]
    private Collection $timeRules;

    /** @var Collection<int, GeolocatedObjectDefinition> */
    #[ORM\OneToMany(targetEntity: GeolocatedObjectDefinition::class, mappedBy: 'mapDefinition', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => SortDirection::Ascending])]
    private Collection $geolocatedObjects;

    public function __construct(
        string $name,
        float $defaultLatitude,
        float $defaultLongitude,
        int $defaultZoomLevel,
        int $refreshInterval,
        int $lastKnownPositionMaxAge,
        ?string $customMessage,
        DateTimeImmutable $createdAt,
    ) {
        $this->name = $name;
        $this->defaultLatitude = Coordinates::roundDefaultCoordinate($defaultLatitude);
        $this->defaultLongitude = Coordinates::roundDefaultCoordinate($defaultLongitude);
        $this->defaultZoomLevel = $defaultZoomLevel;
        $this->refreshInterval = $refreshInterval;
        $this->lastKnownPositionMaxAge = $lastKnownPositionMaxAge;
        $this->customMessage = $customMessage;
        $this->createdAt = $createdAt;
        $this->updatedAt = $createdAt;
        $this->timeRules = new ArrayCollection();
        $this->geolocatedObjects = new ArrayCollection();
    }

    public function updateSettings(
        string $name,
        float $defaultLatitude,
        float $defaultLongitude,
        int $defaultZoomLevel,
        int $refreshInterval,
        int $lastKnownPositionMaxAge,
        ?string $customMessage,
        DateTimeImmutable $updatedAt,
    ): void {
        $this->name = $name;
        $this->defaultLatitude = Coordinates::roundDefaultCoordinate($defaultLatitude);
        $this->defaultLongitude = Coordinates::roundDefaultCoordinate($defaultLongitude);
        $this->defaultZoomLevel = $defaultZoomLevel;
        $this->refreshInterval = $refreshInterval;
        $this->lastKnownPositionMaxAge = $lastKnownPositionMaxAge;
        $this->customMessage = $customMessage;
        $this->updatedAt = $updatedAt;
    }

    public function closeManually(DateTimeImmutable $closedAt, ?DateTimeImmutable $reopensAt): void
    {
        // The column keeps the wall clock time without its zone, and reads it back in the default zone.
        $storedZone = new DateTimeZone(date_default_timezone_get());

        $this->manualClosureStartedAt = $closedAt->setTimezone($storedZone);
        $this->manualClosureReopensAt = $reopensAt?->setTimezone($storedZone);
    }

    public function reopenManually(): void
    {
        $this->manualClosureStartedAt = null;
        $this->manualClosureReopensAt = null;
    }

    /**
     * @param list<string>                                    $days
     * @param list<array{startTime: string, endTime: string}> $timeSlots
     */
    public function appendTimeRule(array $days, TimeRuleMode $mode, array $timeSlots): TimeRuleDefinition
    {
        $nextPosition = $this->timeRules->count();
        $timeRule = new TimeRuleDefinition($this, $nextPosition, $days, $mode, $timeSlots);
        $this->timeRules->add($timeRule);

        return $timeRule;
    }

    /**
     * Only for a map that is not stored yet: reading the objects of a stored map would decrypt them.
     *
     * @param array<mixed>|null $queryParameters
     *
     * @throws LogicException when the map is already stored
     */
    public function appendGeolocatedObject(
        string $name,
        ?string $url,
        ?array $queryParameters,
        ?string $latitudeJsonPath,
        ?string $longitudeJsonPath,
        bool $sandboxEnabled,
    ): GeolocatedObjectDefinition {
        if (null !== $this->id) {
            throw new LogicException('A geolocated object is added to a stored map through MapDefinitionRepository::findNextGeolocatedObjectPosition().');
        }

        $nextPosition = GeolocatedObjectDefinition::positionAfter($this->findHighestGeolocatedObjectPosition());
        $geolocatedObject = new GeolocatedObjectDefinition(
            $this,
            $nextPosition,
            $name,
            $url,
            $queryParameters,
            $latitudeJsonPath,
            $longitudeJsonPath,
            $sandboxEnabled,
        );
        $this->geolocatedObjects->add($geolocatedObject);

        return $geolocatedObject;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDefaultLatitude(): float
    {
        return $this->defaultLatitude;
    }

    public function getDefaultLongitude(): float
    {
        return $this->defaultLongitude;
    }

    public function getDefaultZoomLevel(): int
    {
        return $this->defaultZoomLevel;
    }

    public function getRefreshInterval(): int
    {
        return $this->refreshInterval;
    }

    public function getLastKnownPositionMaxAge(): int
    {
        return $this->lastKnownPositionMaxAge;
    }

    public function getCustomMessage(): ?string
    {
        return $this->customMessage;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getTimeRulesVersion(): int
    {
        return $this->timeRulesVersion;
    }

    public function getManualClosure(): ?ManualClosure
    {
        if (null === $this->manualClosureStartedAt) {
            return null;
        }

        return new ManualClosure($this->manualClosureStartedAt, $this->manualClosureReopensAt);
    }

    /**
     * @return Collection<int, TimeRuleDefinition>
     */
    public function getTimeRules(): Collection
    {
        return $this->timeRules;
    }

    /**
     * @return Collection<int, GeolocatedObjectDefinition>
     */
    public function getGeolocatedObjects(): Collection
    {
        return $this->geolocatedObjects;
    }

    private function findHighestGeolocatedObjectPosition(): ?int
    {
        $positions = array_map(
            static fn(GeolocatedObjectDefinition $geolocatedObject): int => $geolocatedObject->getPosition(),
            $this->geolocatedObjects->getValues(),
        );

        if ([] === $positions) {
            return null;
        }

        return max($positions);
    }
}
