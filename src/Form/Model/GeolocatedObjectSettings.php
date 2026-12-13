<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Enum\GeolocationSourceType;
use App\Security\SecretQueryParameterKey;
use App\Validator\GeolocatedObjectNameRequirements;
use App\Validator\HttpSourceRequirements;
use App\Validator\QueryParameterKeyRequirements;
use App\Validator\UniqueGeolocatedObjectName;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[UniqueGeolocatedObjectName]
final class GeolocatedObjectSettings
{
    public const string SOURCE_TEST_VALIDATION_GROUP = 'source_test';

    public const array HTTP_SOURCE_PROPERTY_BY_PIVOT_KEY = [
        'url' => 'url',
        'latitude_json_path' => 'latitudeJsonPath',
        'longitude_json_path' => 'longitudeJsonPath',
    ];

    public ?int $mapDefinitionId = null;

    public ?int $geolocatedObjectId = null;

    #[GeolocatedObjectNameRequirements]
    public ?string $name = null;

    #[Assert\NotNull(message: 'Choisissez un type de source.', groups: ['Default', self::SOURCE_TEST_VALIDATION_GROUP])]
    public ?GeolocationSourceType $sourceType = GeolocationSourceType::Http;

    public ?string $url = null;

    /** @var array<int|string, QueryParameterSettings> */
    public array $queryParameters = [];

    public ?string $latitudeJsonPath = null;

    public ?string $longitudeJsonPath = null;

    /** @var list<string> */
    public array $storedSecretQueryParameterKeys = [];

    public static function forNewObject(MapDefinition $mapDefinition): self
    {
        $geolocatedObjectSettings = new self();
        $geolocatedObjectSettings->mapDefinitionId = $mapDefinition->getId();

        return $geolocatedObjectSettings;
    }

    public static function fromGeolocatedObjectDefinition(MapDefinition $mapDefinition, GeolocatedObjectDefinition $geolocatedObject): self
    {
        $geolocatedObjectSettings = new self();
        $geolocatedObjectSettings->mapDefinitionId = $mapDefinition->getId();
        $geolocatedObjectSettings->geolocatedObjectId = $geolocatedObject->getId();
        $geolocatedObjectSettings->name = $geolocatedObject->getName();
        $geolocatedObjectSettings->sourceType = GeolocationSourceType::fromSandboxEnabled($geolocatedObject->isSandboxEnabled());
        $geolocatedObjectSettings->url = $geolocatedObject->getUrl();
        $geolocatedObjectSettings->latitudeJsonPath = $geolocatedObject->getLatitudeJsonPath();
        $geolocatedObjectSettings->longitudeJsonPath = $geolocatedObject->getLongitudeJsonPath();

        foreach ($geolocatedObject->getQueryParameters() ?? [] as $storedKey => $storedValue) {
            $storedKeyAsString = (string) $storedKey;
            $storedValueIsSecret = SecretQueryParameterKey::isSecretParameter($storedKeyAsString, $storedValue);
            $geolocatedObjectSettings->queryParameters[] = QueryParameterSettings::fromStoredParameter($storedKeyAsString, $storedValue, $storedValueIsSecret);

            if ($storedValueIsSecret) {
                $geolocatedObjectSettings->storedSecretQueryParameterKeys[] = $storedKeyAsString;
            }
        }

        return $geolocatedObjectSettings;
    }

    #[Assert\Callback(groups: ['Default', self::SOURCE_TEST_VALIDATION_GROUP])]
    public function validateHttpSourceFields(ExecutionContextInterface $context): void
    {
        if (!$this->isHttpSource()) {
            return;
        }

        $validator = $context->getValidator();

        foreach (HttpSourceRequirements::constraintsByPivotKey() as $pivotKey => $constraint) {
            $propertyName = self::HTTP_SOURCE_PROPERTY_BY_PIVOT_KEY[$pivotKey];
            $validator->inContext($context)->atPath($propertyName)->validate($this->{$propertyName}, $constraint, Constraint::DEFAULT_GROUP);
        }
    }

    #[Assert\Callback]
    public function validateQueryParameters(ExecutionContextInterface $context): void
    {
        if (!$this->isHttpSource()) {
            return;
        }

        $validator = $context->getValidator();
        $alreadySeenKeys = [];

        foreach ($this->queryParameters as $rowIndex => $queryParameter) {
            $key = $queryParameter->key;
            $violationCountBeforeKeyValidation = $context->getViolations()->count();
            $validator->inContext($context)->atPath(sprintf('queryParameters[%s].key', $rowIndex))->validate($key, new QueryParameterKeyRequirements());
            $keyIsRefused = $context->getViolations()->count() > $violationCountBeforeKeyValidation;

            $validator->inContext($context)->atPath(sprintf('queryParameters[%s].value', $rowIndex))->validate(
                $queryParameter->value,
                new Assert\Charset(encodings: 'UTF-8', message: "La valeur du paramètre contient des caractères qui ne sont pas en UTF-8\u{202F}: saisissez-la de nouveau."),
            );
            if ($keyIsRefused || null === $key) {
                continue;
            }

            if (isset($alreadySeenKeys[$key])) {
                $context->buildViolation('Deux paramètres portent la clé « {{ key }} ».')
                    ->setParameter('{{ key }}', $key)
                    ->atPath(sprintf('queryParameters[%s].key', $rowIndex))
                    ->addViolation();
            }
            $alreadySeenKeys[$key] = true;

            if ($this->isSecretRenamedToNonSecretWithoutValue($queryParameter)) {
                $context->buildViolation("Saisissez à nouveau la valeur : sous une clé qui n'évoque pas un secret, elle serait affichée en clair.")
                    ->atPath(sprintf('queryParameters[%s].value', $rowIndex))
                    ->addViolation();
            }

            if ($this->isNewSecretWithoutValue($queryParameter)) {
                $context->buildViolation('Saisissez la valeur de ce paramètre secret.')
                    ->atPath(sprintf('queryParameters[%s].value', $rowIndex))
                    ->addViolation();
            }
        }
    }

    /**
     * @param array<mixed>|null $storedQueryParameters
     *
     * @return array<mixed>|null
     */
    public function toQueryParameterValues(?array $storedQueryParameters): ?array
    {
        $queryParameterValues = [];
        foreach ($this->queryParameters as $queryParameter) {
            $key = $queryParameter->key ?? '';
            if ('' === $key) {
                continue;
            }

            $queryParameterValues[$key] = $this->resolveQueryParameterValue($queryParameter, $storedQueryParameters ?? []);
        }

        if ([] === $queryParameterValues) {
            return null;
        }

        return $queryParameterValues;
    }

    public function createGeolocatedObjectDefinition(MapDefinition $mapDefinition, int $position): GeolocatedObjectDefinition
    {
        return new GeolocatedObjectDefinition(
            $mapDefinition,
            $position,
            (string) $this->name,
            $this->getUrlOrNull(),
            $this->toQueryParameterValues(null),
            $this->getLatitudeJsonPathOrNull(),
            $this->getLongitudeJsonPathOrNull(),
            $this->isSandboxEnabled(),
        );
    }

    public function applyTo(GeolocatedObjectDefinition $geolocatedObject): void
    {
        $geolocatedObject->updateSource(
            (string) $this->name,
            $this->getUrlOrNull(),
            $this->toQueryParameterValues($geolocatedObject->getQueryParameters()),
            $this->getLatitudeJsonPathOrNull(),
            $this->getLongitudeJsonPathOrNull(),
            $this->isSandboxEnabled(),
        );
    }

    public function getUrlOrNull(): ?string
    {
        return $this->emptyStringToNull($this->url);
    }

    public function getLatitudeJsonPathOrNull(): ?string
    {
        return $this->emptyStringToNull($this->latitudeJsonPath);
    }

    public function getLongitudeJsonPathOrNull(): ?string
    {
        return $this->emptyStringToNull($this->longitudeJsonPath);
    }

    public function isSandboxEnabled(): bool
    {
        return $this->sourceType?->isSandboxEnabled() ?? false;
    }

    /**
     * @param array<mixed> $storedQueryParameters
     */
    private function resolveQueryParameterValue(QueryParameterSettings $queryParameter, array $storedQueryParameters): mixed
    {
        $key = $queryParameter->key ?? '';
        $submittedValue = $queryParameter->value ?? '';
        $storedKey = $queryParameter->storedKey;
        $isStoredEntry = null !== $storedKey && array_key_exists($storedKey, $storedQueryParameters);

        if (!$isStoredEntry) {
            return $submittedValue;
        }

        $storedValue = $storedQueryParameters[$storedKey];

        if ('' === $submittedValue) {
            $keepsStoredSecret = SecretQueryParameterKey::isSecretParameter($storedKey, $storedValue)
                && SecretQueryParameterKey::isSecretParameter($key, $storedValue);

            return $keepsStoredSecret ? $storedValue : '';
        }

        $isUnchangedText = $submittedValue === QueryParameterSettings::formatStoredValue($storedValue);

        return $isUnchangedText ? $storedValue : $submittedValue;
    }

    private function isSecretRenamedToNonSecretWithoutValue(QueryParameterSettings $queryParameter): bool
    {
        $storedKey = $queryParameter->storedKey;
        if (null === $storedKey || !$this->hasStoredSecretValue($storedKey) || !SecretQueryParameterKey::matches($storedKey)) {
            return false;
        }

        $keyIsSecret = SecretQueryParameterKey::matches($queryParameter->key ?? '');
        $valueIsEmpty = null === $queryParameter->value || '' === $queryParameter->value;

        return !$keyIsSecret && $valueIsEmpty;
    }

    private function isNewSecretWithoutValue(QueryParameterSettings $queryParameter): bool
    {
        $keyIsSecret = SecretQueryParameterKey::matches($queryParameter->key ?? '');
        $valueIsEmpty = null === $queryParameter->value || '' === $queryParameter->value;
        $keepsAStoredSecret = null !== $queryParameter->storedKey && $this->hasStoredSecretValue($queryParameter->storedKey);

        return $keyIsSecret && $valueIsEmpty && !$keepsAStoredSecret;
    }

    private function hasStoredSecretValue(string $storedKey): bool
    {
        return in_array($storedKey, $this->storedSecretQueryParameterKeys, true);
    }

    private function isHttpSource(): bool
    {
        return $this->sourceType?->isHttp() ?? false;
    }

    private function emptyStringToNull(?string $value): ?string
    {
        if ('' === $value) {
            return null;
        }

        return $value;
    }
}
