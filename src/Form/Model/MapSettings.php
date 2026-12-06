<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Entity\MapDefinition;
use App\Validator\CustomMessageRequirements;
use App\Validator\DefaultLatitudeRequirements;
use App\Validator\DefaultLongitudeRequirements;
use App\Validator\DefaultZoomLevelRequirements;
use App\Validator\MapNameRequirements;
use App\Validator\RefreshIntervalRequirements;
use App\Validator\UniqueMapName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[UniqueMapName]
final class MapSettings
{
    public ?int $mapDefinitionId = null;

    public ?string $originalName = null;

    public ?int $storedRefreshIntervalInMilliseconds = null;

    #[MapNameRequirements]
    public ?string $name = null;

    #[DefaultLatitudeRequirements]
    public ?float $defaultLatitude = null;

    #[DefaultLongitudeRequirements]
    public ?float $defaultLongitude = null;

    #[DefaultZoomLevelRequirements]
    public ?int $defaultZoomLevel = null;

    public ?int $refreshIntervalInSeconds = null;

    #[CustomMessageRequirements]
    public ?string $customMessage = null;

    public bool $renameConfirmed = false;

    public static function fromMapDefinition(MapDefinition $mapDefinition): self
    {
        $mapSettings = new self();
        $mapSettings->mapDefinitionId = $mapDefinition->getId();
        $mapSettings->originalName = $mapDefinition->getName();
        $mapSettings->storedRefreshIntervalInMilliseconds = $mapDefinition->getRefreshInterval();
        $mapSettings->name = $mapDefinition->getName();
        $mapSettings->defaultLatitude = $mapDefinition->getDefaultLatitude();
        $mapSettings->defaultLongitude = $mapDefinition->getDefaultLongitude();
        $mapSettings->defaultZoomLevel = $mapDefinition->getDefaultZoomLevel();
        $mapSettings->refreshIntervalInSeconds = (int) ceil($mapDefinition->getRefreshInterval() / RefreshIntervalRequirements::MILLISECONDS_PER_SECOND);
        $mapSettings->customMessage = $mapDefinition->getCustomMessage();

        return $mapSettings;
    }

    #[RefreshIntervalRequirements]
    public function getRefreshInterval(): ?int
    {
        if (null === $this->refreshIntervalInSeconds) {
            return null;
        }

        // Clamped just outside the accepted range: a huge value would overflow into a float on the multiplication.
        $firstRefusedSecondsAbove = intdiv(RefreshIntervalRequirements::MAXIMUM_IN_MILLISECONDS, RefreshIntervalRequirements::MILLISECONDS_PER_SECOND) + 1;
        $firstRefusedSecondsBelow = intdiv(RefreshIntervalRequirements::MINIMUM_IN_MILLISECONDS, RefreshIntervalRequirements::MILLISECONDS_PER_SECOND) - 1;
        $clampedSeconds = max($firstRefusedSecondsBelow, min($this->refreshIntervalInSeconds, $firstRefusedSecondsAbove));

        return $clampedSeconds * RefreshIntervalRequirements::MILLISECONDS_PER_SECOND;
    }

    public function getCustomMessageOrNull(): ?string
    {
        if (null === $this->customMessage || '' === trim($this->customMessage)) {
            return null;
        }

        return $this->customMessage;
    }

    public function isStoredRefreshIntervalRounded(): bool
    {
        if (null === $this->storedRefreshIntervalInMilliseconds) {
            return false;
        }

        return 0 !== $this->storedRefreshIntervalInMilliseconds % RefreshIntervalRequirements::MILLISECONDS_PER_SECOND;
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

        $context->buildViolation('Renommer la carte change son adresse publique : /{{ originalName }} ne répondra plus et les iframes existantes cesseront de fonctionner. Cochez la case pour confirmer.')
            ->setParameter('{{ originalName }}', $this->originalName)
            ->atPath('renameConfirmed')
            ->addViolation();
    }
}
