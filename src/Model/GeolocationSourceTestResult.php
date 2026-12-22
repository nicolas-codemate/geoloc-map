<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\GeolocationSourceTestFailure;
use App\Security\DisplayedValueFormatter;
use App\Security\GeolocationSourceUrlRedactor;

final readonly class GeolocationSourceTestResult
{
    private const int MAXIMUM_LISTED_KEYS = 50;

    private const int MAXIMUM_KEY_LENGTH = 64;

    /**
     * @param list<string>|null $availableKeys null when the value before the missing segment is not an object or a list
     */
    private function __construct(
        public ?GeolocationSourceTestFailure $failure,
        public string $requestedUrlDescription,
        public ?int $httpStatusCode,
        public ?int $durationInMilliseconds,
        public ?float $latitude,
        public ?float $longitude,
        public ?string $receivedContentType,
        public ?string $failedCoordinateLabel,
        public ?string $failedJsonPath,
        public ?string $missingSegment,
        public ?array $availableKeys,
        public ?string $receivedValue,
    ) {
    }

    public static function succeeded(
        string $requestedUrlDescription,
        int $httpStatusCode,
        int $durationInMilliseconds,
        float $latitude,
        float $longitude,
    ): self {
        return new self(
            failure: null,
            requestedUrlDescription: $requestedUrlDescription,
            httpStatusCode: $httpStatusCode,
            durationInMilliseconds: $durationInMilliseconds,
            latitude: $latitude,
            longitude: $longitude,
            receivedContentType: null,
            failedCoordinateLabel: null,
            failedJsonPath: null,
            missingSegment: null,
            availableKeys: null,
            receivedValue: null,
        );
    }

    /**
     * @param list<string> $secretValuesToMask sent to the source, which may echo them in its response
     * @param list<string>|null $availableKeys
     */
    public static function failed(
        GeolocationSourceTestFailure $failure,
        string $requestedUrlDescription,
        array $secretValuesToMask,
        ?int $httpStatusCode = null,
        ?int $durationInMilliseconds = null,
        ?string $receivedContentType = null,
        ?string $failedCoordinateLabel = null,
        ?string $failedJsonPath = null,
        ?string $missingSegment = null,
        ?array $availableKeys = null,
        mixed $receivedValue = null,
    ): self {
        return new self(
            failure: $failure,
            requestedUrlDescription: $requestedUrlDescription,
            httpStatusCode: $httpStatusCode,
            durationInMilliseconds: $durationInMilliseconds,
            latitude: null,
            longitude: null,
            receivedContentType: null === $receivedContentType ? null : self::maskSecretValuesThenTruncate($receivedContentType, DisplayedValueFormatter::MAXIMUM_DISPLAYED_VALUE_LENGTH, $secretValuesToMask),
            failedCoordinateLabel: $failedCoordinateLabel,
            failedJsonPath: $failedJsonPath,
            missingSegment: $missingSegment,
            availableKeys: null === $availableKeys ? null : self::truncateKeys($availableKeys, $secretValuesToMask),
            receivedValue: self::describeReceivedValue($failure, $receivedValue, $secretValuesToMask),
        );
    }

    public function isSuccessful(): bool
    {
        return null === $this->failure;
    }

    public function describeInFrench(): string
    {
        return match ($this->failure) {
            null => 'La source répond.',
            GeolocationSourceTestFailure::Unreachable => $this->describeUnreachableInFrench(),
            GeolocationSourceTestFailure::TlsCertificate => 'Le certificat TLS de la source n\'a pas pu être vérifié, souvent parce que le serveur n\'envoie pas sa chaîne de certificats complète. Voir frankenphp/trusted-ca-certificates/README.md.',
            GeolocationSourceTestFailure::HttpStatus => $this->describeHttpStatusInFrench(),
            GeolocationSourceTestFailure::EmptyBody => sprintf(
                'La réponse de la source est vide (statut HTTP %d, type de contenu reçu : %s).',
                $this->httpStatusCode,
                $this->receivedContentType ?? 'aucun',
            ),
            GeolocationSourceTestFailure::NotJson => sprintf(
                'La réponse n\'est pas du JSON (type de contenu reçu : %s).',
                $this->receivedContentType ?? 'aucun',
            ),
            GeolocationSourceTestFailure::JsonNeitherObjectNorList => 'La réponse est du JSON, mais ni un objet ni une liste : aucune position ne peut y être lue.',
            GeolocationSourceTestFailure::CoordinatePathNotFound => $this->describeMissingPathSegmentInFrench(),
            GeolocationSourceTestFailure::NonNumericValue => sprintf(
                'La %s reçue n\'est pas un nombre : %s.',
                $this->failedCoordinateLabel,
                $this->receivedValue,
            ),
            GeolocationSourceTestFailure::CoordinateOutOfRange => sprintf(
                'Coordonnée hors plage : la %s reçue vaut %s. Une latitude va de %d à %d, une longitude de %d à %d.',
                $this->failedCoordinateLabel,
                $this->receivedValue,
                Coordinates::MINIMUM_LATITUDE,
                Coordinates::MAXIMUM_LATITUDE,
                Coordinates::MINIMUM_LONGITUDE,
                Coordinates::MAXIMUM_LONGITUDE,
            ),
        };
    }

    public function getOpenStreetMapUrl(): ?string
    {
        if (null === $this->latitude || null === $this->longitude) {
            return null;
        }

        return sprintf(
            'https://www.openstreetmap.org/?mlat=%1$s&mlon=%2$s#map=17/%1$s/%2$s',
            $this->latitude,
            $this->longitude,
        );
    }

    private function describeUnreachableInFrench(): string
    {
        $elapsedPart = '';
        if (null !== $this->durationInMilliseconds) {
            $elapsedSeconds = number_format($this->durationInMilliseconds / 1000, 1, ',', '');
            $elapsedPart = '0,0' === $elapsedSeconds ? ' après moins d\'une seconde' : ' après ' . $elapsedSeconds . ' s';
        }

        return sprintf(
            'La source est injoignable%s (hôte introuvable, connexion refusée ou délai de 5 secondes dépassé). Vérifiez l\'adresse et qu\'elle est accessible depuis le serveur qui héberge geoloc-map.',
            $elapsedPart,
        );
    }

    private function describeHttpStatusInFrench(): string
    {
        $message = sprintf('La source a répondu avec le statut HTTP %d.', $this->httpStatusCode);

        if (401 === $this->httpStatusCode || 403 === $this->httpStatusCode) {
            $message .= ' Vérifiez la clé d\'API.';
        }

        return $message;
    }

    private function describeMissingPathSegmentInFrench(): string
    {
        $messageStart = sprintf(
            'Le segment « %s » du chemin de la %s « %s » est introuvable',
            $this->missingSegment,
            $this->failedCoordinateLabel,
            $this->failedJsonPath,
        );

        if (null === $this->availableKeys) {
            return $messageStart . ' : la valeur qui le précède n\'est ni un objet ni une liste.';
        }

        if ([] === $this->availableKeys) {
            return $messageStart . '. Aucune clé à ce niveau.';
        }

        return $messageStart . '. Clés présentes à ce niveau : ' . implode(', ', $this->availableKeys) . '.';
    }

    /**
     * @param list<string> $availableKeys
     * @param list<string> $secretValuesToMask
     *
     * @return list<string>
     */
    private static function truncateKeys(array $availableKeys, array $secretValuesToMask): array
    {
        $listedKeys = array_map(
            static fn (string $key): string => self::maskSecretValuesThenTruncate($key, self::MAXIMUM_KEY_LENGTH, $secretValuesToMask),
            array_slice($availableKeys, 0, self::MAXIMUM_LISTED_KEYS),
        );

        $omittedKeysCount = count($availableKeys) - count($listedKeys);
        if ($omittedKeysCount > 0) {
            $listedKeys[] = 1 === $omittedKeysCount ? '… et 1 autre' : sprintf('… et %d autres', $omittedKeysCount);
        }

        return $listedKeys;
    }

    /**
     * @param list<string> $secretValuesToMask
     */
    private static function describeReceivedValue(GeolocationSourceTestFailure $failure, mixed $receivedValue, array $secretValuesToMask): ?string
    {
        return match ($failure) {
            GeolocationSourceTestFailure::NonNumericValue,
            GeolocationSourceTestFailure::CoordinateOutOfRange => self::encodeReceivedValue($receivedValue, $secretValuesToMask),
            GeolocationSourceTestFailure::Unreachable,
            GeolocationSourceTestFailure::TlsCertificate,
            GeolocationSourceTestFailure::HttpStatus,
            GeolocationSourceTestFailure::EmptyBody,
            GeolocationSourceTestFailure::NotJson,
            GeolocationSourceTestFailure::JsonNeitherObjectNorList,
            GeolocationSourceTestFailure::CoordinatePathNotFound => null,
        };
    }

    /**
     * @param list<string> $secretValuesToMask
     */
    private static function encodeReceivedValue(mixed $receivedValue, array $secretValuesToMask): string
    {
        $encodedReceivedValue = DisplayedValueFormatter::encodeNonFiniteNumberAsTextOrAsJsonText($receivedValue);

        // INF and -INF are written by the application from the decoded number, so they cannot hold a secret echoed by the source.
        if (DisplayedValueFormatter::isNonFiniteNumber($receivedValue)) {
            return $encodedReceivedValue;
        }

        return self::maskSecretValuesThenTruncate(
            $encodedReceivedValue,
            DisplayedValueFormatter::MAXIMUM_DISPLAYED_VALUE_LENGTH,
            $secretValuesToMask,
        );
    }

    /**
     * @param list<string> $secretValuesToMask
     */
    private static function maskSecretValuesThenTruncate(string $text, int $maximumLength, array $secretValuesToMask): string
    {
        // Masked first: a secret cut by the truncation would no longer be recognized.
        $maskedText = GeolocationSourceUrlRedactor::maskSecretValues($text, $secretValuesToMask);

        return DisplayedValueFormatter::truncate($maskedText, $maximumLength);
    }
}
