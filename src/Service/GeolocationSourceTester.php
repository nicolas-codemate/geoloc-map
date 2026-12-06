<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\GeolocationSourceTestFailure;
use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use App\HttpClient\LastResponseRecordingHttpClient;
use App\Model\GeolocatableObject;
use App\Model\GeolocationSourceTestResult;
use App\Security\GeolocationSourceUrlRedactor;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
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
        $recordingHttpClient = new LastResponseRecordingHttpClient($this->httpClient->withOptions([
            'timeout' => self::TIMEOUT_IN_SECONDS,
            'max_duration' => self::TIMEOUT_IN_SECONDS,
            'max_redirects' => self::MAXIMUM_REDIRECTS,
        ]));

        $geolocatableObject = new GeolocatableObject(
            name: $objectName ?? '',
            url: $url,
            method: 'GET',
            queryParams: $queryParameters,
            latitudeJsonPath: $latitudeJsonPath,
            longitudeJsonPath: $longitudeJsonPath,
            httpClient: $recordingHttpClient,
            sandbox: false,
        );

        $result = $this->fetchAndClassify(
            $geolocatableObject,
            $recordingHttpClient,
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
        LastResponseRecordingHttpClient $recordingHttpClient,
        string $requestedUrlDescription,
        array $secretValuesToMask,
    ): GeolocationSourceTestResult {
        try {
            $coordinates = $geolocatableObject->fetchGeolocationData();
        } catch (HttpExceptionInterface $exception) {
            return GeolocationSourceTestResult::failed(
                GeolocationSourceTestFailure::HttpStatus,
                $requestedUrlDescription,
                $secretValuesToMask,
                httpStatusCode: $exception->getResponse()->getStatusCode(),
                durationInMilliseconds: $this->readDurationInMilliseconds($exception->getResponse()),
            );
        } catch (DecodingExceptionInterface) {
            $lastResponse = $recordingHttpClient->getLastResponse();

            return GeolocationSourceTestResult::failed(
                $this->classifyUnreadableBody($lastResponse),
                $requestedUrlDescription,
                $secretValuesToMask,
                httpStatusCode: $lastResponse?->getStatusCode(),
                durationInMilliseconds: $this->readDurationInMilliseconds($lastResponse),
                receivedContentType: $lastResponse?->getHeaders(false)['content-type'][0] ?? null,
            );
        } catch (TransportExceptionInterface $exception) {
            $requestedUrls = [$geolocatableObject->url, $recordingHttpClient->getLastResponse()?->getInfo('url')];
            $failure = $this->isTlsFailure($exception->getMessage(), $requestedUrls)
                ? GeolocationSourceTestFailure::TlsCertificate
                : GeolocationSourceTestFailure::Unreachable;

            return GeolocationSourceTestResult::failed($failure, $requestedUrlDescription, $secretValuesToMask);
        } catch (InvalidCoordinatePathException $exception) {
            $lastResponse = $recordingHttpClient->getLastResponse();

            return GeolocationSourceTestResult::failed(
                GeolocationSourceTestFailure::CoordinatePathNotFound,
                $requestedUrlDescription,
                $secretValuesToMask,
                httpStatusCode: $lastResponse?->getStatusCode(),
                durationInMilliseconds: $this->readDurationInMilliseconds($lastResponse),
                failedCoordinateLabel: $exception->jsonPath === $geolocatableObject->latitudeJsonPath ? 'latitude' : 'longitude',
                failedJsonPath: $exception->jsonPath,
                missingSegment: $exception->missingSegment,
                availableKeys: $exception->availableKeys,
            );
        } catch (InvalidCoordinateException $exception) {
            $lastResponse = $recordingHttpClient->getLastResponse();
            $latitudeIsNumeric = is_numeric($exception->latitudeValue);

            return GeolocationSourceTestResult::failed(
                GeolocationSourceTestFailure::NonNumericValue,
                $requestedUrlDescription,
                $secretValuesToMask,
                httpStatusCode: $lastResponse?->getStatusCode(),
                durationInMilliseconds: $this->readDurationInMilliseconds($lastResponse),
                failedCoordinateLabel: $latitudeIsNumeric ? 'longitude' : 'latitude',
                receivedValue: $latitudeIsNumeric ? $exception->longitudeValue : $exception->latitudeValue,
            );
        }

        if (null === $coordinates) {
            throw new \LogicException('A successful geolocation fetch of an HTTP source always returns coordinates.');
        }

        $lastResponse = $recordingHttpClient->getLastResponse();

        return GeolocationSourceTestResult::succeeded(
            $requestedUrlDescription,
            $lastResponse?->getStatusCode() ?? 0,
            $this->readDurationInMilliseconds($lastResponse) ?? 0,
            $coordinates->latitude,
            $coordinates->longitude,
        );
    }

    private function classifyUnreadableBody(?ResponseInterface $response): GeolocationSourceTestFailure
    {
        $responseBody = $response?->getContent(false) ?? '';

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

    private function readDurationInMilliseconds(?ResponseInterface $response): ?int
    {
        if (null === $response) {
            return null;
        }

        $totalTimeInSeconds = $response->getInfo('total_time');

        return is_numeric($totalTimeInSeconds) ? (int) round((float) $totalTimeInSeconds * 1000) : null;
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
