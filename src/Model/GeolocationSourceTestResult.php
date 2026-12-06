<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\GeolocationSourceTestFailure;

final readonly class GeolocationSourceTestResult
{
    private const int MAXIMUM_LISTED_KEYS = 50;

    private const int MAXIMUM_KEY_LENGTH = 64;

    private const int MAXIMUM_DISPLAYED_VALUE_LENGTH = 100;

    private const string TRUNCATION_MARK = '…';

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
     * @param list<string>|null $availableKeys
     */
    public static function failed(
        GeolocationSourceTestFailure $failure,
        string $requestedUrlDescription,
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
            receivedContentType: null === $receivedContentType ? null : self::truncateText($receivedContentType, self::MAXIMUM_DISPLAYED_VALUE_LENGTH),
            failedCoordinateLabel: $failedCoordinateLabel,
            failedJsonPath: $failedJsonPath,
            missingSegment: $missingSegment,
            availableKeys: null === $availableKeys ? null : self::truncateKeys($availableKeys),
            receivedValue: self::describeReceivedValue($failure, $receivedValue),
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
            GeolocationSourceTestFailure::Unreachable => 'La source est injoignable (hôte introuvable, connexion refusée ou délai de 5 secondes dépassé). Vérifiez l\'adresse et qu\'elle est accessible depuis le conteneur.',
            GeolocationSourceTestFailure::TlsCertificate => 'Le certificat TLS de la source n\'a pas pu être vérifié, souvent parce que le serveur n\'envoie pas sa chaîne de certificats complète. Voir frankenphp/trusted-ca-certificates/README.md.',
            GeolocationSourceTestFailure::HttpStatus => $this->describeHttpStatusInFrench(),
            GeolocationSourceTestFailure::NotJson => sprintf(
                'La réponse n\'est pas du JSON (type de contenu reçu : %s).',
                $this->receivedContentType ?? 'aucun',
            ),
            GeolocationSourceTestFailure::CoordinatePathNotFound => $this->describeMissingPathSegmentInFrench(),
            GeolocationSourceTestFailure::NonNumericValue => sprintf(
                'La %s reçue n\'est pas un nombre : %s.',
                $this->failedCoordinateLabel,
                $this->receivedValue,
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
            'Le segment « %s » du chemin de la %s « %s » est introuvable',
            $this->missingSegment,
            $this->failedCoordinateLabel,
            $this->failedJsonPath,
        );

        if (null === $this->availableKeys) {
            return $messageStart . ' : la valeur qui le précède n\'est ni un objet ni une liste.';
        }

        if ([] === $this->availableKeys) {
            return $messageStart . '. Aucune clé à ce niveau.';
        }

        return $messageStart . '. Clés présentes à ce niveau : ' . implode(', ', $this->availableKeys) . '.';
    }

    /**
     * @param list<string> $availableKeys
     *
     * @return list<string>
     */
    private static function truncateKeys(array $availableKeys): array
    {
        $listedKeys = array_map(
            static fn (string $key): string => self::truncateText($key, self::MAXIMUM_KEY_LENGTH),
            array_slice($availableKeys, 0, self::MAXIMUM_LISTED_KEYS),
        );

        $omittedKeysCount = count($availableKeys) - count($listedKeys);
        if ($omittedKeysCount > 0) {
            $listedKeys[] = sprintf('… et %d autres', $omittedKeysCount);
        }

        return $listedKeys;
    }

    private static function describeReceivedValue(GeolocationSourceTestFailure $failure, mixed $receivedValue): ?string
    {
        if (GeolocationSourceTestFailure::NonNumericValue !== $failure) {
            return null;
        }

        $encodedValue = json_encode($receivedValue, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return self::truncateText(false === $encodedValue ? '' : $encodedValue, self::MAXIMUM_DISPLAYED_VALUE_LENGTH);
    }

    private static function truncateText(string $text, int $maximumLength): string
    {
        if (mb_strlen($text) <= $maximumLength) {
            return $text;
        }

        return mb_substr($text, 0, $maximumLength) . self::TRUNCATION_MARK;
    }
}
