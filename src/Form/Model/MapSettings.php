<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Entity\MapDefinition;
use App\Model\MapConfig;
use App\Model\NewMapStartView;
use App\Validator\CustomMessageRequirements;
use App\Validator\DefaultLatitudeRequirements;
use App\Validator\DefaultLongitudeRequirements;
use App\Validator\DefaultZoomLevelRequirements;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\MapNameRequirements;
use App\Validator\RefreshIntervalRequirements;
use App\Validator\UniqueMapName;
use DateTimeImmutable;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[UniqueMapName]
final class MapSettings
{
    private const string RENAME_WARNING = "Renommer la carte change son adresse publique : /{{ originalName }} ne répondra plus et les iframes qui l'utilisent cesseront de fonctionner. Son adresse dans l'administration change aussi.";

    public ?int $mapDefinitionId = null;

    /**
     * An import or a restore stores a new map under the same name, with a new id: this one tells which map the page showed.
     */
    public ?int $displayedMapId = null;

    public ?string $originalName = null;

    public ?int $storedRefreshIntervalInMilliseconds = null;

    public ?int $storedLastKnownPositionMaxAgeInSeconds = null;

    #[MapNameRequirements]
    public ?string $name = null;

    #[DefaultLatitudeRequirements]
    public ?float $defaultLatitude = null;

    #[DefaultLongitudeRequirements]
    public ?float $defaultLongitude = null;

    #[DefaultZoomLevelRequirements]
    public ?int $defaultZoomLevel = null;

    public ?int $refreshIntervalInSeconds = null;

    public ?int $lastKnownPositionMaxAgeInMinutes = null;

    #[CustomMessageRequirements]
    public ?string $customMessage = null;

    public bool $renameConfirmed = false;

    public static function describeRenameWarning(string $originalName): string
    {
        return str_replace('{{ originalName }}', $originalName, self::RENAME_WARNING);
    }

    public static function forNewMap(): self
    {
        $mapSettings = new self();
        $mapSettings->defaultLatitude = NewMapStartView::LATITUDE;
        $mapSettings->defaultLongitude = NewMapStartView::LONGITUDE;
        $mapSettings->defaultZoomLevel = MapConfig::DEFAULT_ZOOM_LEVEL;
        $mapSettings->refreshIntervalInSeconds = intdiv(MapConfig::DEFAULT_REFRESH_INTERVAL, RefreshIntervalRequirements::MILLISECONDS_PER_SECOND);
        $mapSettings->lastKnownPositionMaxAgeInMinutes = intdiv(MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE, LastKnownPositionMaxAgeRequirements::SECONDS_PER_MINUTE);

        return $mapSettings;
    }

    public static function fromMapDefinition(MapDefinition $mapDefinition): self
    {
        $mapSettings = new self();
        $mapSettings->mapDefinitionId = $mapDefinition->getId();
        $mapSettings->displayedMapId = $mapDefinition->getId();
        $mapSettings->originalName = $mapDefinition->getName();
        $mapSettings->storedRefreshIntervalInMilliseconds = $mapDefinition->getRefreshInterval();
        $mapSettings->storedLastKnownPositionMaxAgeInSeconds = $mapDefinition->getLastKnownPositionMaxAge();
        $mapSettings->name = $mapDefinition->getName();
        $mapSettings->defaultLatitude = $mapDefinition->getDefaultLatitude();
        $mapSettings->defaultLongitude = $mapDefinition->getDefaultLongitude();
        $mapSettings->defaultZoomLevel = $mapDefinition->getDefaultZoomLevel();
        $mapSettings->refreshIntervalInSeconds = $mapSettings->getStoredRefreshIntervalInSecondsRoundedUp();
        $mapSettings->lastKnownPositionMaxAgeInMinutes = $mapSettings->getStoredLastKnownPositionMaxAgeInMinutesRoundedUp();
        $mapSettings->customMessage = $mapDefinition->getCustomMessage();

        return $mapSettings;
    }

    public function createMapDefinition(DateTimeImmutable $createdAt): MapDefinition
    {
        return new MapDefinition(
            (string) $this->name,
            (float) $this->defaultLatitude,
            (float) $this->defaultLongitude,
            (int) $this->defaultZoomLevel,
            (int) $this->getRefreshInterval(),
            (int) $this->getLastKnownPositionMaxAge(),
            $this->getCustomMessageOrNull(),
            $createdAt,
        );
    }

    public function applyTo(MapDefinition $mapDefinition, DateTimeImmutable $updatedAt): void
    {
        $mapDefinition->updateSettings(
            (string) $this->name,
            (float) $this->defaultLatitude,
            (float) $this->defaultLongitude,
            (int) $this->defaultZoomLevel,
            (int) $this->getRefreshInterval(),
            (int) $this->getLastKnownPositionMaxAge(),
            $this->getCustomMessageOrNull(),
            $updatedAt,
        );
    }

    #[RefreshIntervalRequirements]
    public function getRefreshInterval(): ?int
    {
        if (null === $this->refreshIntervalInSeconds) {
            return null;
        }

        return self::convertToStoredUnitClampedJustOutsideAcceptedRange(
            $this->refreshIntervalInSeconds,
            RefreshIntervalRequirements::MINIMUM_IN_MILLISECONDS,
            RefreshIntervalRequirements::MAXIMUM_IN_MILLISECONDS,
            RefreshIntervalRequirements::MILLISECONDS_PER_SECOND,
        );
    }

    #[LastKnownPositionMaxAgeRequirements]
    public function getLastKnownPositionMaxAge(): ?int
    {
        if (null === $this->lastKnownPositionMaxAgeInMinutes) {
            return null;
        }

        return self::convertToStoredUnitClampedJustOutsideAcceptedRange(
            $this->lastKnownPositionMaxAgeInMinutes,
            LastKnownPositionMaxAgeRequirements::MINIMUM_IN_SECONDS,
            LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS,
            LastKnownPositionMaxAgeRequirements::SECONDS_PER_MINUTE,
        );
    }

    private static function convertToStoredUnitClampedJustOutsideAcceptedRange(
        int $valueInFormUnit,
        int $minimumInStoredUnit,
        int $maximumInStoredUnit,
        int $storedUnitsPerFormUnit,
    ): int {
        // Clamped just outside the accepted range: a huge value would overflow into a float on the multiplication.
        $firstRefusedValueAbove = intdiv($maximumInStoredUnit, $storedUnitsPerFormUnit) + 1;
        $firstRefusedValueBelow = intdiv($minimumInStoredUnit, $storedUnitsPerFormUnit) - 1;
        $clampedValueInFormUnit = max($firstRefusedValueBelow, min($valueInFormUnit, $firstRefusedValueAbove));

        return $clampedValueInFormUnit * $storedUnitsPerFormUnit;
    }

    public function getCustomMessageOrNull(): ?string
    {
        if (null === $this->customMessage || '' === trim($this->customMessage)) {
            return null;
        }

        return $this->customMessage;
    }

    public function getStoredRefreshIntervalInSecondsRoundedUp(): ?int
    {
        return self::roundUpToFormUnit($this->storedRefreshIntervalInMilliseconds, RefreshIntervalRequirements::MILLISECONDS_PER_SECOND);
    }

    public function isStoredRefreshIntervalRounded(): bool
    {
        return self::isRoundedInFormUnit($this->storedRefreshIntervalInMilliseconds, RefreshIntervalRequirements::MILLISECONDS_PER_SECOND);
    }

    public function getStoredLastKnownPositionMaxAgeInMinutesRoundedUp(): ?int
    {
        return self::roundUpToFormUnit($this->storedLastKnownPositionMaxAgeInSeconds, LastKnownPositionMaxAgeRequirements::SECONDS_PER_MINUTE);
    }

    public function isStoredLastKnownPositionMaxAgeRounded(): bool
    {
        return self::isRoundedInFormUnit($this->storedLastKnownPositionMaxAgeInSeconds, LastKnownPositionMaxAgeRequirements::SECONDS_PER_MINUTE);
    }

    private static function roundUpToFormUnit(?int $storedValue, int $storedUnitsPerFormUnit): ?int
    {
        if (null === $storedValue) {
            return null;
        }

        return (int) ceil($storedValue / $storedUnitsPerFormUnit);
    }

    private static function isRoundedInFormUnit(?int $storedValue, int $storedUnitsPerFormUnit): bool
    {
        if (null === $storedValue) {
            return false;
        }

        return 0 !== $storedValue % $storedUnitsPerFormUnit;
    }

    #[Assert\Callback]
    public function validateRenameIsConfirmed(ExecutionContextInterface $context): void
    {
        if (null === $this->originalName || null === $this->name) {
            return;
        }

        if ($this->name === $this->originalName || $this->renameConfirmed) {
            return;
        }

        $context->buildViolation(self::describeRenameWarning($this->originalName) . ' Cochez la case pour confirmer.')
            ->atPath('renameConfirmed')
            ->addViolation();
    }
}
