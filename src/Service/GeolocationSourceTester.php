<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\GeolocationSourceTestFailure;
use App\Exception\CoordinateOutOfRangeException;
use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use App\Model\GeolocatableObject;
use App\Model\GeolocationSourceTestResult;
use App\Security\GeolocationSourceUrlRedactor;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[WithMonologChannel('admin_source_test')]
final readonly class GeolocationSourceTester
{
    private const int TIMEOUT_IN_SECONDS = 5;

    private const int MAXIMUM_REDIRECTS = 3;

    private const string NEW_OBJECT_LOG_NAME = '(nouvel objet)';

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $queryParameters
     */
    public function testSource(
        string $mapName,
        ?string $objectName,
        string $url,
        array $queryParameters,
        string $latitudeJsonPath,
        string $longitudeJsonPath,
    ): GeolocationSourceTestResult {
        $definitionArguments = [
            'name' => $objectName ?? '',
            'url' => $url,
            'method' => 'GET',
            'queryParams' => $queryParameters,
            'latitudeJsonPath' => $latitudeJsonPath,
            'longitudeJsonPath' => $longitudeJsonPath,
            'sandbox' => false,
        ];

        $geolocatableObject = GeolocatableObject::fromDefinition(
            $mapName,
            $definitionArguments,
            $this->httpClient->withOptions([
                'timeout' => self::TIMEOUT_IN_SECONDS,
                'max_duration' => self::TIMEOUT_IN_SECONDS,
                'max_redirects' => self::MAXIMUM_REDIRECTS,
            ]),
            $this->clock,
        );

        $testStartedAt = $this->clock->now();

        $result = $this->fetchAndClassify(
            $geolocatableObject,
            $testStartedAt,
            GeolocationSourceUrlRedactor::describeRequestedUrl($url, $queryParameters),
            GeolocationSourceUrlRedactor::listSecretQueryParameterValues($url, $queryParameters),
        );

        $this->logResult($mapName, $objectName, $result);

        return $result;
    }

    /**
     * @param list<string> $secretValuesToMask
     */
    private function fetchAndClassify(
        GeolocatableObject $geolocatableObject,
        \DateTimeImmutable $testStartedAt,
        string $requestedUrlDescription,
        array $secretValuesToMask,
    ): GeolocationSourceTestResult {
        try {
            $response = $geolocatableObject->requestGeolocationSource();
        } catch (TransportExceptionInterface $exception) {
            return $this->classifyTransportFailure($exception, $geolocatableObject, null, $testStartedAt, $requestedUrlDescription, $secretValuesToMask);
        }

        try {
            $coordinates = $geolocatableObject->extractCoordinates($response);
        } catch (HttpExceptionInterface) {
            return $this->failedWithResponse(GeolocationSourceTestFailure::HttpStatus, $response, $requestedUrlDescription, $secretValuesToMask);
        } catch (DecodingExceptionInterface) {
            return $this->failedWithResponse(
                $this->classifyUnreadableBody($response),
                $response,
                $requestedUrlDescription,
                $secretValuesToMask,
                receivedContentType: $response->getHeaders(false)['content-type'][0] ?? null,
            );
        } catch (TransportExceptionInterface $exception) {
            return $this->classifyTransportFailure($exception, $geolocatableObject, $response, $testStartedAt, $requestedUrlDescription, $secretValuesToMask);
        } catch (InvalidCoordinatePathException $exception) {
            return $this->failedWithResponse(
                GeolocationSourceTestFailure::CoordinatePathNotFound,
                $response,
                $requestedUrlDescription,
                $secretValuesToMask,
                failedCoordinateLabel: $exception->jsonPath === $geolocatableObject->latitudeJsonPath ? 'latitude' : 'longitude',
                failedJsonPath: $exception->jsonPath,
                missingSegment: $exception->missingSegment,
                availableKeys: $exception->availableKeys,
            );
        } catch (CoordinateOutOfRangeException $exception) {
            return $this->failedWithResponse(
                GeolocationSourceTestFailure::CoordinateOutOfRange,
                $response,
                $requestedUrlDescription,
                $secretValuesToMask,
                failedCoordinateLabel: $exception->coordinateLabel,
                receivedValue: $exception->receivedValue,
            );
        } catch (InvalidCoordinateException $exception) {
            $latitudeIsNumeric = is_numeric($exception->latitudeValue);

            return $this->failedWithResponse(
                GeolocationSourceTestFailure::NonNumericValue,
                $response,
                $requestedUrlDescription,
                $secretValuesToMask,
                failedCoordinateLabel: $latitudeIsNumeric ? 'longitude' : 'latitude',
                receivedValue: $latitudeIsNumeric ? $exception->longitudeValue : $exception->latitudeValue,
            );
        }

        return GeolocationSourceTestResult::succeeded(
            $requestedUrlDescription,
            $response->getStatusCode(),
            $this->readDurationInMilliseconds($response),
            $coordinates->latitude,
            $coordinates->longitude,
        );
    }

    /**
     * @param list<string> $secretValuesToMask
     */
    private function classifyTransportFailure(
        TransportExceptionInterface $exception,
        GeolocatableObject $geolocatableObject,
        ?ResponseInterface $response,
        \DateTimeImmutable $testStartedAt,
        string $requestedUrlDescription,
        array $secretValuesToMask,
    ): GeolocationSourceTestResult {
        $requestedUrls = [$geolocatableObject->url, $response?->getInfo('url')];
        $failure = $this->isTlsFailure($exception->getMessage(), $requestedUrls)
            ? GeolocationSourceTestFailure::TlsCertificate
            : GeolocationSourceTestFailure::Unreachable;

        return GeolocationSourceTestResult::failed(
            $failure,
            $requestedUrlDescription,
            $secretValuesToMask,
            durationInMilliseconds: $this->measureElapsedMilliseconds($testStartedAt),
        );
    }

    private function measureElapsedMilliseconds(\DateTimeImmutable $startedAt): int
    {
        $elapsedSeconds = (float) $this->clock->now()->format('U.u') - (float) $startedAt->format('U.u');

        return (int) round($elapsedSeconds * 1000);
    }

    /**
     * @param list<string> $secretValuesToMask
     * @param list<string>|null $availableKeys
     */
    private function failedWithResponse(
        GeolocationSourceTestFailure $failure,
        ResponseInterface $response,
        string $requestedUrlDescription,
        array $secretValuesToMask,
        ?string $receivedContentType = null,
        ?string $failedCoordinateLabel = null,
        ?string $failedJsonPath = null,
        ?string $missingSegment = null,
        ?array $availableKeys = null,
        mixed $receivedValue = null,
    ): GeolocationSourceTestResult {
        return GeolocationSourceTestResult::failed(
            $failure,
            $requestedUrlDescription,
            $secretValuesToMask,
            httpStatusCode: $response->getStatusCode(),
            durationInMilliseconds: $this->readDurationInMilliseconds($response),
            receivedContentType: $receivedContentType,
            failedCoordinateLabel: $failedCoordinateLabel,
            failedJsonPath: $failedJsonPath,
            missingSegment: $missingSegment,
            availableKeys: $availableKeys,
            receivedValue: $receivedValue,
        );
    }

    private function classifyUnreadableBody(ResponseInterface $response): GeolocationSourceTestFailure
    {
        $responseBody = $response->getContent(false);

        if ('' === $responseBody) {
            return GeolocationSourceTestFailure::EmptyBody;
        }

        return json_validate($responseBody)
            ? GeolocationSourceTestFailure::JsonNeitherObjectNorList
            : GeolocationSourceTestFailure::NotJson;
    }

    /**
     * @param list<mixed> $requestedUrls
     */
    private function isTlsFailure(string $transportMessage, array $requestedUrls): bool
    {
        // HttpClient quotes the requested URL in its message, and curl names the host in its own error:
        // an address containing "ssl" or "certificate" must not decide the diagnosis.
        $transportError = preg_replace('/"[^"]*"/', '', $transportMessage) ?? '';

        foreach ($requestedUrls as $requestedUrl) {
            $requestedHost = is_string($requestedUrl) ? parse_url($requestedUrl, PHP_URL_HOST) : null;
            if (is_string($requestedHost) && '' !== $requestedHost) {
                $transportError = str_ireplace($requestedHost, '', $transportError);
            }
        }

        return 1 === preg_match('/SSL|certificate/i', $transportError);
    }

    private function readDurationInMilliseconds(ResponseInterface $response): int
    {
        return (int) round((float) $response->getInfo('total_time') * 1000);
    }

    private function logResult(string $mapName, ?string $objectName, GeolocationSourceTestResult $result): void
    {
        $this->logger->info(
            sprintf(
                'Geolocation source test of object "%s" on map "%s": %s',
                $objectName ?? self::NEW_OBJECT_LOG_NAME,
                $mapName,
                $result->failure->value ?? 'success',
            ),
            [
                'url' => $result->requestedUrlDescription,
                'httpStatusCode' => $result->httpStatusCode,
                'durationInMilliseconds' => $result->durationInMilliseconds,
            ],
        );
    }
}
