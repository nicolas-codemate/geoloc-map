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
    private const int MAXIMUM_REDIRECTS = 3;

    private const string NEW_OBJECT_LOG_NAME = '(nouvel objet)';

    /**
     * curl holds this value from the start of the TLS handshake until a certificate is verified: a handshake cut by a timeout and a refused host name both read it.
     */
    private const int CERTIFICATE_VERIFICATION_NOT_FINISHED = 1;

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
                'timeout' => MapConfigBuilder::SOURCE_TIMEOUT_IN_SECONDS,
                'max_duration' => MapConfigBuilder::SOURCE_TIMEOUT_IN_SECONDS,
                'max_redirects' => self::MAXIMUM_REDIRECTS,
                'capture_peer_cert_chain' => true,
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
        } catch (TransportExceptionInterface) {
            return $this->classifyTransportFailure(null, $testStartedAt, $requestedUrlDescription, $secretValuesToMask);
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
        } catch (TransportExceptionInterface) {
            return $this->classifyTransportFailure($response, $testStartedAt, $requestedUrlDescription, $secretValuesToMask);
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
        ?ResponseInterface $response,
        \DateTimeImmutable $testStartedAt,
        string $requestedUrlDescription,
        array $secretValuesToMask,
    ): GeolocationSourceTestResult {
        $failure = $this->isTlsFailure($response)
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

    private function isTlsFailure(?ResponseInterface $response): bool
    {
        if (null === $response) {
            return false;
        }

        $certificateVerificationResult = (int) ($response->getInfo('ssl_verify_result') ?? 0);

        if (self::CERTIFICATE_VERIFICATION_NOT_FINISHED === $certificateVerificationResult) {
            return $this->hasReceivedACertificate($response);
        }

        return 0 !== $certificateVerificationResult;
    }

    private function hasReceivedACertificate(ResponseInterface $response): bool
    {
        $receivedCertificates = $response->getInfo('certinfo');

        return is_array($receivedCertificates) && [] !== $receivedCertificates;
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
