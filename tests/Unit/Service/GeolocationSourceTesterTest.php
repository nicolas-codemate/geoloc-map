<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\GeolocationSourceTestFailure;
use App\Model\GeolocationSourceTestResult;
use App\Service\GeolocationSourceTester;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class GeolocationSourceTesterTest extends TestCase
{
    private const string SOURCE_URL = 'https://tracker.example.test/position';
    private const string SECRET_VALUE = 'SECRET-VALUE-4f9a';
    private const string URL_PASSWORD = 'S3cretPass';
    private const string URL_WITH_USER_NAME_AND_PASSWORD = 'https://tracker:S3cretPass@tracker.example.test/position';
    private const array JSON_CONTENT_TYPE_HEADERS = ['content-type' => 'application/json'];

    private BufferingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new BufferingLogger();
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
    }

    public function testValidSourceReturnsCoordinatesStatusAndOpenStreetMapLink(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('{"latitude": 48.8575, "longitude": 2.3514}', ['http_code' => 200]),
        );

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(48.8575, $result->latitude);
        $this->assertSame(2.3514, $result->longitude);
        $this->assertSame(200, $result->httpStatusCode);
        $this->assertSame('La source répond.', $result->describeInFrench());
        $this->assertSame(
            'https://www.openstreetmap.org/?mlat=48.8575&mlon=2.3514#map=17/48.8575/2.3514',
            $result->getOpenStreetMapUrl(),
        );
    }

    public function testNestedPathsAreRead(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('{"data": {"lat": "48.1", "lng": 2}}'),
            latitudeJsonPath: 'data.lat',
            longitudeJsonPath: 'data.lng',
        );

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(48.1, $result->latitude);
        $this->assertSame(2.0, $result->longitude);
    }

    public function testRequestOptionsLimitDurationAndRedirects(): void
    {
        $receivedOptions = [];
        $httpClient = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$receivedOptions): MockResponse {
                $receivedOptions = $options;

                return new MockResponse('{"latitude": 1, "longitude": 2}');
            },
        );

        $this->createTester($httpClient)->testSource('my_car', 'Car', self::SOURCE_URL, ['device' => 'abc'], 'latitude', 'longitude');

        $this->assertSame(5.0, $receivedOptions['timeout']);
        $this->assertSame(5.0, $receivedOptions['max_duration']);
        $this->assertSame(3, $receivedOptions['max_redirects']);
        $this->assertTrue($receivedOptions['capture_peer_cert_chain']);
    }

    public function testUnreachableSource(): void
    {
        $result = $this->testSourceAnswering(new MockResponse('', ['error' => 'Could not resolve host: tracker.example.test']));

        $this->assertSame(GeolocationSourceTestFailure::Unreachable, $result->failure);
        $this->assertStringContainsString('La source est injoignable', $result->describeInFrench());
        $this->assertStringContainsString('délai de 5 secondes', $result->describeInFrench());
        $this->assertStringContainsString('serveur qui héberge geoloc-map', $result->describeInFrench());
    }

    public function testUnreachableSourceStatesTheTimeSpentBeforeGivingUp(): void
    {
        $clock = new MockClock();
        $httpClient = new MockHttpClient(static function () use ($clock): MockResponse {
            $clock->sleep(9.4);

            return new MockResponse('', ['error' => 'Could not resolve host: tracker.example.test']);
        });

        $result = (new GeolocationSourceTester($httpClient, $this->logger, $clock))->testSource('my_car', 'Car', self::SOURCE_URL, [], 'latitude', 'longitude');

        $this->assertSame(GeolocationSourceTestFailure::Unreachable, $result->failure);
        $this->assertStringContainsString('La source est injoignable après 9,4 s', $result->describeInFrench());
        $this->assertStringContainsString('serveur qui héberge geoloc-map', $result->describeInFrench());
        $this->assertStringNotContainsString('conteneur', $result->describeInFrench());
    }

    /**
     * @return iterable<string, array{float, non-empty-string}>
     */
    public static function timeSpentBeforeGivingUpProvider(): iterable
    {
        yield 'immediate failure' => [0.0, 'La source est injoignable après moins d\'une seconde (hôte introuvable'];
        yield 'failure that rounds down to zero' => [0.049, 'La source est injoignable après moins d\'une seconde (hôte introuvable'];
        yield 'failure that rounds up to a tenth of a second' => [0.05, 'La source est injoignable après 0,1 s (hôte introuvable'];
    }

    /**
     * @param non-empty-string $expectedSentenceStart
     */
    #[DataProvider('timeSpentBeforeGivingUpProvider')]
    public function testUnreachableSourceNeverStatesZeroSecondsSpent(float $secondsSpent, string $expectedSentenceStart): void
    {
        $clock = new MockClock();
        $httpClient = new MockHttpClient(static function () use ($clock, $secondsSpent): MockResponse {
            $clock->sleep($secondsSpent);

            return new MockResponse('', ['error' => 'Connection refused']);
        });

        $result = (new GeolocationSourceTester($httpClient, $this->logger, $clock))->testSource('my_car', 'Car', self::SOURCE_URL, [], 'latitude', 'longitude');

        $this->assertStringStartsWith($expectedSentenceStart, $result->describeInFrench());
        $this->assertStringNotContainsString('0,0 s', $result->describeInFrench());
    }

    /**
     * @return iterable<string, array{int, list<array<string, string>>}>
     */
    public static function failedTlsVerificationResultProvider(): iterable
    {
        yield 'self-signed certificate' => [18, []];
        yield 'host name not matching the certificate' => [1, [['Subject' => 'CN = other.example.test']]];
    }

    /**
     * @param list<array<string, string>> $receivedCertificates
     */
    #[DataProvider('failedTlsVerificationResultProvider')]
    public function testFailedTlsVerificationIsReportedAsTlsCertificateWhateverTheTransportMessage(int $sslVerifyResult, array $receivedCertificates): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('', ['error' => 'Unable to reach the server', 'ssl_verify_result' => $sslVerifyResult, 'certinfo' => $receivedCertificates]),
        );

        $this->assertSame(GeolocationSourceTestFailure::TlsCertificate, $result->failure);
        $this->assertStringContainsString('frankenphp/trusted-ca-certificates/README.md', $result->describeInFrench());
    }

    public function testTlsHandshakeTimingOutBeforeAnyCertificateIsReportedAsUnreachable(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('', ['error' => 'Connection timed out after 5000 milliseconds', 'ssl_verify_result' => 1, 'certinfo' => []]),
        );

        $this->assertSame(GeolocationSourceTestFailure::Unreachable, $result->failure);
    }

    public function testTransportMessageMentioningACertificateIsNotEnoughForATlsDiagnosis(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('', ['error' => 'SSL certificate problem: self-signed certificate', 'ssl_verify_result' => 0]),
        );

        $this->assertSame(GeolocationSourceTestFailure::Unreachable, $result->failure);
    }

    public function testTransportFailureWithoutVerifyResultIsReportedAsUnreachable(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('', ['error' => 'SSL certificate problem: unable to get local issuer certificate']),
        );

        $this->assertSame(GeolocationSourceTestFailure::Unreachable, $result->failure);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function networkFailureOnAnAddressContainingSslOrCertificateProvider(): iterable
    {
        yield 'unresolvable host containing ssl' => [
            'http://ssl-tracker.invalid/position',
            [],
            'Could not resolve host: ssl-tracker.invalid for "http://ssl-tracker.invalid/position".',
        ];
        yield 'refused connection, path containing certificates' => [
            'http://127.0.0.1:18001/certificates/42',
            [],
            'Failed to connect to 127.0.0.1 port 18001 after 0 ms: Could not connect to server for "http://127.0.0.1:18001/certificates/42".',
        ];
        yield 'refused connection, query parameter value certificate' => [
            'http://127.0.0.1:18001/position',
            ['layer' => 'certificate'],
            'Failed to connect to 127.0.0.1 port 18001 after 0 ms: Could not connect to server for "http://127.0.0.1:18001/position?layer=certificate".',
        ];
        yield 'refused connection, query parameter name ssl' => [
            'http://127.0.0.1:18001/position',
            ['ssl' => '0'],
            'Failed to connect to 127.0.0.1 port 18001 after 0 ms: Could not connect to server for "http://127.0.0.1:18001/position?ssl=0".',
        ];
        yield 'no answer in time from a host containing certificate' => [
            'https://certificate-registry.example.test/position',
            [],
            'Idle timeout reached for "https://certificate-registry.example.test/position".',
        ];
    }

    /**
     * @param array<string, string> $queryParameters
     */
    #[DataProvider('networkFailureOnAnAddressContainingSslOrCertificateProvider')]
    public function testNetworkFailureOnAnAddressContainingSslOrCertificateIsReportedAsUnreachable(
        string $url,
        array $queryParameters,
        string $transportMessage,
    ): void {
        $result = $this->testSourceAnswering(
            new MockResponse('', ['error' => $transportMessage, 'ssl_verify_result' => 0]),
            url: $url,
            queryParameters: $queryParameters,
        );

        $this->assertSame(GeolocationSourceTestFailure::Unreachable, $result->failure, $result->describeInFrench());
    }

    public function testUrlRefusedByTheHttpClientIsReportedAsUnreachableWhateverItsPath(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('{"latitude": 1, "longitude": 2}'),
            url: 'http://tracker.example.test:99999/certificates',
            queryParameters: [],
        );

        $this->assertSame(GeolocationSourceTestFailure::Unreachable, $result->failure, $result->describeInFrench());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function statusAskingForTheApiKeyProvider(): iterable
    {
        yield 'unauthorized' => [401];
        yield 'forbidden' => [403];
    }

    #[DataProvider('statusAskingForTheApiKeyProvider')]
    public function testUnauthorizedOrForbiddenStatusAddsTheApiKeyHint(int $httpStatusCode): void
    {
        $result = $this->testSourceAnswering(new MockResponse('{}', ['http_code' => $httpStatusCode]));

        $this->assertSame(GeolocationSourceTestFailure::HttpStatus, $result->failure);
        $this->assertSame($httpStatusCode, $result->httpStatusCode);
        $this->assertSame(
            sprintf('La source a répondu avec le statut HTTP %d. Vérifiez la clé d\'API.', $httpStatusCode),
            $result->describeInFrench(),
        );
    }

    public function testServerErrorStatusHasNoApiKeyHint(): void
    {
        $result = $this->testSourceAnswering(new MockResponse('{}', ['http_code' => 500]));

        $this->assertSame(GeolocationSourceTestFailure::HttpStatus, $result->failure);
        $this->assertSame('La source a répondu avec le statut HTTP 500.', $result->describeInFrench());
    }

    public function testHtmlResponseIsNotJson(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('<html></html>', ['response_headers' => ['content-type' => 'text/html']]),
        );

        $this->assertSame(GeolocationSourceTestFailure::NotJson, $result->failure);
        $this->assertSame('La réponse n\'est pas du JSON (type de contenu reçu : text/html).', $result->describeInFrench());
    }

    public function testNotJsonWithoutContentType(): void
    {
        $result = $this->testSourceAnswering(new MockResponse('not json'));

        $this->assertSame(GeolocationSourceTestFailure::NotJson, $result->failure);
        $this->assertSame('La réponse n\'est pas du JSON (type de contenu reçu : aucun).', $result->describeInFrench());
    }

    public function testTruncatedJsonIsNotJson(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('{"latitude": 48.8575, "longi', ['response_headers' => self::JSON_CONTENT_TYPE_HEADERS]),
        );

        $this->assertSame(GeolocationSourceTestFailure::NotJson, $result->failure);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validJsonThatIsNeitherAnObjectNorAListProvider(): iterable
    {
        yield 'null' => ['null'];
        yield 'string' => ['"offline"'];
        yield 'number' => ['42'];
        yield 'boolean' => ['false'];
    }

    #[DataProvider('validJsonThatIsNeitherAnObjectNorAListProvider')]
    public function testValidJsonThatIsNeitherAnObjectNorAListIsNotAnnouncedAsNotJson(string $responseBody): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse($responseBody, ['response_headers' => self::JSON_CONTENT_TYPE_HEADERS]),
        );

        $this->assertSame(GeolocationSourceTestFailure::JsonNeitherObjectNorList, $result->failure);
        $this->assertSame(
            'La réponse est du JSON, mais ni un objet ni une liste : aucune position ne peut y être lue.',
            $result->describeInFrench(),
        );
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function successfulStatusOfAnEmptyBodyProvider(): iterable
    {
        yield 'status 200' => [200];
        yield 'status 204' => [204];
    }

    #[DataProvider('successfulStatusOfAnEmptyBodyProvider')]
    public function testEmptyBodyIsAnnouncedAsEmptyWithItsStatus(int $httpStatusCode): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('', ['http_code' => $httpStatusCode, 'response_headers' => self::JSON_CONTENT_TYPE_HEADERS]),
        );

        $this->assertSame(GeolocationSourceTestFailure::EmptyBody, $result->failure);
        $this->assertSame(
            sprintf('La réponse de la source est vide (statut HTTP %d, type de contenu reçu : application/json).', $httpStatusCode),
            $result->describeInFrench(),
        );
    }

    public function testEmptyJsonObjectIsReportedAsAMissingPath(): void
    {
        $result = $this->testSourceAnswering(new MockResponse('{}', ['response_headers' => self::JSON_CONTENT_TYPE_HEADERS]));

        $this->assertSame(GeolocationSourceTestFailure::CoordinatePathNotFound, $result->failure);
    }

    public function testWrongLatitudePathListsTheKeysAtThatLevel(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('{"latitude": 48.8575, "longitude": 2.3514}'),
            latitudeJsonPath: 'lat',
        );

        $this->assertSame(GeolocationSourceTestFailure::CoordinatePathNotFound, $result->failure);
        $this->assertSame('latitude', $result->failedCoordinateLabel);
        $this->assertSame('lat', $result->missingSegment);
        $this->assertSame(['latitude', 'longitude'], $result->availableKeys);
        $this->assertSame(
            'Le segment « lat » du chemin de la latitude « lat » est introuvable. Clés présentes à ce niveau : latitude, longitude.',
            $result->describeInFrench(),
        );
    }

    public function testWrongLongitudePathIsLabelledLongitude(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('{"latitude": 48.8575, "longitude": 2.3514}'),
            longitudeJsonPath: 'data.lng',
        );

        $this->assertSame('longitude', $result->failedCoordinateLabel);
        $this->assertSame('data', $result->missingSegment);
        $this->assertSame(
            'Le segment « data » du chemin de la longitude « data.lng » est introuvable. Clés présentes à ce niveau : latitude, longitude.',
            $result->describeInFrench(),
        );
    }

    public function testPathThroughAScalarValue(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('{"position": "unknown", "longitude": 2}'),
            latitudeJsonPath: 'position.lat',
        );

        $this->assertNull($result->availableKeys);
        $this->assertSame(
            'Le segment « lat » du chemin de la latitude « position.lat » est introuvable : la valeur qui le précède n\'est ni un objet ni une liste.',
            $result->describeInFrench(),
        );
    }

    public function testPathInAnEmptyObject(): void
    {
        $result = $this->testSourceAnswering(
            new MockResponse('{"data": {}, "longitude": 2}'),
            latitudeJsonPath: 'data.lat',
        );

        $this->assertSame([], $result->availableKeys);
        $this->assertStringEndsWith('Aucune clé à ce niveau.', $result->describeInFrench());
    }

    public function testNonNumericLatitude(): void
    {
        $result = $this->testSourceAnswering(new MockResponse('{"latitude": "abc", "longitude": 2}'));

        $this->assertSame(GeolocationSourceTestFailure::NonNumericValue, $result->failure);
        $this->assertSame('La latitude reçue n\'est pas un nombre : "abc".', $result->describeInFrench());
    }

    public function testNonNumericLongitude(): void
    {
        $result = $this->testSourceAnswering(new MockResponse('{"latitude": 48.8, "longitude": null}'));

        $this->assertSame('La longitude reçue n\'est pas un nombre : null.', $result->describeInFrench());
    }

    public function testLatitudeOutsideItsRange(): void
    {
        $result = $this->testSourceAnswering(new MockResponse('{"latitude": 123.4, "longitude": 2}'));

        $this->assertSame(GeolocationSourceTestFailure::CoordinateOutOfRange, $result->failure);
        $this->assertSame(
            'Coordonnée hors plage : la latitude reçue vaut 123.4. Une latitude va de -90 à 90, une longitude de -180 à 180.',
            $result->describeInFrench(),
        );
    }

    public function testInfiniteLongitudeIsShownAsInfinite(): void
    {
        $result = $this->testSourceAnswering(new MockResponse('{"latitude": 48.8, "longitude": 1e999}'));

        $this->assertSame(GeolocationSourceTestFailure::CoordinateOutOfRange, $result->failure);
        $this->assertSame(
            'Coordonnée hors plage : la longitude reçue vaut INF. Une latitude va de -90 à 90, une longitude de -180 à 180.',
            $result->describeInFrench(),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function infiniteValueAndSecretWrittenInItProvider(): iterable
    {
        yield 'INF holding the secret I' => ['1e999', 'I', 'INF'];
        yield 'INF holding the secret NF' => ['1e999', 'NF', 'INF'];
        yield '-INF holding the secret -' => ['-1e999', '-', '-INF'];
    }

    #[DataProvider('infiniteValueAndSecretWrittenInItProvider')]
    public function testInfiniteValueIsNeverMaskedSinceTheSourceDidNotWriteIt(
        string $infiniteLongitudeInTheResponse,
        string $secretValue,
        string $expectedDisplayedValue,
    ): void {
        $result = $this->testSourceAnswering(
            new MockResponse('{"latitude": 48.8, "longitude": ' . $infiniteLongitudeInTheResponse . '}'),
            queryParameters: ['apikey' => $secretValue],
        );

        $this->assertSame(
            'Coordonnée hors plage : la longitude reçue vaut ' . $expectedDisplayedValue . '. Une latitude va de -90 à 90, une longitude de -180 à 180.',
            $result->describeInFrench(),
        );
    }

    public function testLongReceivedValueIsTruncated(): void
    {
        $longValue = str_repeat('x', 300);
        $result = $this->testSourceAnswering(new MockResponse(json_encode(['latitude' => $longValue, 'longitude' => 2], JSON_THROW_ON_ERROR)));

        $this->assertLessThanOrEqual(102, mb_strlen((string) $result->receivedValue));
        $this->assertStringEndsWith('…', (string) $result->receivedValue);
    }

    public function testAvailableKeysAreTruncated(): void
    {
        $manyKeys = [];
        for ($keyIndex = 0; $keyIndex < 60; ++$keyIndex) {
            $manyKeys['key' . $keyIndex . str_repeat('k', 100)] = $keyIndex;
        }

        $result = $this->testSourceAnswering(new MockResponse(json_encode($manyKeys, JSON_THROW_ON_ERROR)));

        $this->assertCount(51, $result->availableKeys ?? []);
        $this->assertSame('… et 10 autres', $result->availableKeys[50]);
        $this->assertSame(65, mb_strlen($result->availableKeys[0]));
    }

    public function testASingleOmittedKeyIsWrittenInTheSingular(): void
    {
        $result = $this->testSourceAnswering(new MockResponse(json_encode(array_fill_keys(range(1000, 1050), 'value'), JSON_THROW_ON_ERROR)));

        $this->assertCount(51, $result->availableKeys ?? []);
        $this->assertSame('… et 1 autre', $result->availableKeys[50]);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function responsesCarryingTheSecretInTheirMessages(): iterable
    {
        yield 'transport failure with the requested url' => [new MockResponse('', ['error' => 'SSL certificate problem for ' . self::SOURCE_URL . '?apikey=' . self::SECRET_VALUE, 'ssl_verify_result' => 18])];
        yield 'unreachable with the requested url' => [new MockResponse('', ['error' => 'Could not resolve ' . self::SOURCE_URL . '?apikey=' . self::SECRET_VALUE])];
        yield 'unauthorized' => [new MockResponse('{}', ['http_code' => 401])];
        yield 'not json' => [new MockResponse('nope')];
        yield 'wrong path' => [new MockResponse('{"other": 1}')];
        yield 'success' => [new MockResponse('{"latitude": 1, "longitude": 2}')];
    }

    #[DataProvider('responsesCarryingTheSecretInTheirMessages')]
    public function testSecretQueryParameterNeverReachesTheResultNorTheLogs(MockResponse $response): void
    {
        $result = $this->testSourceAnswering($response, queryParameters: ['device' => 'abc', 'apikey' => self::SECRET_VALUE]);

        $this->assertStringNotContainsString(self::SECRET_VALUE, $result->describeInFrench());
        $this->assertStringNotContainsString(self::SECRET_VALUE, $result->requestedUrlDescription);
        $this->assertStringContainsString('apikey=[masqué]', $result->requestedUrlDescription);
        $this->assertStringNotContainsString(self::SECRET_VALUE, serialize($result));

        $loggedEntries = $this->logger->cleanLogs();
        $this->assertCount(1, $loggedEntries);
        $this->assertStringNotContainsString(self::SECRET_VALUE, json_encode($loggedEntries, JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{MockResponse, string, string}>
     */
    public static function responseEchoingTheSecretProvider(): iterable
    {
        yield 'as the value read' => [
            self::createJsonResponse(['args' => ['apikey' => self::SECRET_VALUE], 'longitude' => 2]),
            'args.apikey',
            'La latitude reçue n\'est pas un nombre : "[masqué]".',
        ];
        yield 'inside the value read' => [
            self::createJsonResponse(['args' => ['apikey' => self::SECRET_VALUE], 'longitude' => 2]),
            'args',
            'La latitude reçue n\'est pas un nombre : {"apikey":"[masqué]"}.',
        ];
        yield 'as a key' => [
            self::createJsonResponse(['devices' => [self::SECRET_VALUE => ['lat' => 48.1]], 'longitude' => 2]),
            'devices.lat',
            'Le segment « lat » du chemin de la latitude « devices.lat » est introuvable. Clés présentes à ce niveau : [masqué].',
        ];
        yield 'in the content type' => [
            new MockResponse('nope', ['response_headers' => ['content-type' => 'text/plain; request-key=' . self::SECRET_VALUE]]),
            'latitude',
            'La réponse n\'est pas du JSON (type de contenu reçu : text/plain; request-key=[masqué]).',
        ];
    }

    #[DataProvider('responseEchoingTheSecretProvider')]
    public function testSecretEchoedByTheSourceIsMaskedInTheResultAndAbsentFromTheLogs(
        MockResponse $response,
        string $latitudeJsonPath,
        string $expectedDescription,
    ): void {
        $result = $this->testSourceAnswering(
            $response,
            latitudeJsonPath: $latitudeJsonPath,
            queryParameters: ['device' => 'abc', 'apikey' => self::SECRET_VALUE],
        );

        $this->assertSame($expectedDescription, $result->describeInFrench());
        $this->assertStringNotContainsString(self::SECRET_VALUE, serialize($result));
        $this->assertStringNotContainsString(self::SECRET_VALUE, json_encode($this->logger->cleanLogs(), JSON_THROW_ON_ERROR));
    }

    public function testSecretWrittenInTheUrlAndEchoedByTheSourceIsMasked(): void
    {
        $result = $this->testSourceAnswering(
            self::createJsonResponse(['latitude' => self::SECRET_VALUE, 'longitude' => 2]),
            url: self::SOURCE_URL . '?format=json&access_token=' . self::SECRET_VALUE,
            queryParameters: [],
        );

        $this->assertSame('La latitude reçue n\'est pas un nombre : "[masqué]".', $result->describeInFrench());
        $this->assertStringNotContainsString(self::SECRET_VALUE, serialize($result));
    }

    public function testEchoedSecretLongerThanTheDisplayedLengthIsMaskedBeforeBeingCut(): void
    {
        $longSecretValue = 'LONG-SECRET-' . str_repeat('x9', 100);
        $createEchoingResponse = static fn (): MockResponse => self::createJsonResponse([
            'latitude' => $longSecretValue,
            'devices' => [$longSecretValue => ['lat' => 48.1]],
            'longitude' => 2,
        ]);

        $valueResult = $this->testSourceAnswering($createEchoingResponse(), queryParameters: ['apikey' => $longSecretValue]);
        $keyResult = $this->testSourceAnswering($createEchoingResponse(), latitudeJsonPath: 'devices.lat', queryParameters: ['apikey' => $longSecretValue]);

        $this->assertSame('La latitude reçue n\'est pas un nombre : "[masqué]".', $valueResult->describeInFrench());
        $this->assertSame(['[masqué]'], $keyResult->availableKeys);
        $this->assertStringNotContainsString('LONG-SECRET', serialize($valueResult) . serialize($keyResult));
    }

    public function testEchoedSecretIsMaskedAsItReadsInsideTheJsonTextOfTheValue(): void
    {
        $secretValueWithAQuoteAndABackslash = 'pa"ss\\word-4f9a';
        $result = $this->testSourceAnswering(
            self::createJsonResponse([
                'latitude' => ['echo' => $secretValueWithAQuoteAndABackslash],
                'longitude' => 2,
            ]),
            queryParameters: ['password' => $secretValueWithAQuoteAndABackslash],
        );

        $this->assertSame('La latitude reçue n\'est pas un nombre : {"echo":"[masqué]"}.', $result->describeInFrench());
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function responseToASourceWithUserNameAndPasswordInItsUrlProvider(): iterable
    {
        yield 'success' => [new MockResponse('{"latitude": 1, "longitude": 2}')];
        yield 'unauthorized' => [new MockResponse('{}', ['http_code' => 401])];
        yield 'unreachable' => [new MockResponse('', ['error' => 'Could not resolve host: tracker.example.test'])];
        yield 'wrong path' => [new MockResponse('{"other": 1}')];
    }

    #[DataProvider('responseToASourceWithUserNameAndPasswordInItsUrlProvider')]
    public function testUserNameAndPasswordWrittenInTheUrlAreSentButNeverReachTheResultNorTheLogs(MockResponse $response): void
    {
        $urlReceivedByTheHttpClient = null;
        $authorizationHeaderReceivedByTheHttpClient = null;
        $httpClient = new MockHttpClient(
            static function (string $method, string $url, array $options) use ($response, &$urlReceivedByTheHttpClient, &$authorizationHeaderReceivedByTheHttpClient): MockResponse {
                $urlReceivedByTheHttpClient = $url;
                $authorizationHeaderReceivedByTheHttpClient = $options['normalized_headers']['authorization'][0] ?? null;

                return $response;
            },
        );

        $result = $this->createTester($httpClient)->testSource(
            'my_car',
            'Car',
            self::URL_WITH_USER_NAME_AND_PASSWORD,
            ['device' => 'abc'],
            'latitude',
            'longitude',
        );

        $this->assertSame(self::SOURCE_URL . '?device=abc', $urlReceivedByTheHttpClient);
        $this->assertSame('Authorization: Basic ' . base64_encode('tracker:' . self::URL_PASSWORD), $authorizationHeaderReceivedByTheHttpClient);
        $this->assertSame('https://[redacted]@tracker.example.test/position?device=abc', $result->requestedUrlDescription);
        $this->assertStringNotContainsString(self::URL_PASSWORD, serialize($result));

        $loggedEntries = $this->logger->cleanLogs();
        $this->assertCount(1, $loggedEntries);
        $this->assertStringNotContainsString(self::URL_PASSWORD, json_encode($loggedEntries, JSON_THROW_ON_ERROR));
    }

    public function testEachTestIsLoggedOnceWithItsResult(): void
    {
        $this->testSourceAnswering(new MockResponse('{"latitude": 1, "longitude": 2}', ['http_code' => 200]));

        $loggedEntries = $this->logger->cleanLogs();

        $this->assertCount(1, $loggedEntries);
        [$level, $message, $context] = $loggedEntries[0];
        $this->assertSame('info', $level);
        $this->assertSame('Geolocation source test of object "Car" on map "my_car": success', $message);
        $this->assertSame(200, $context['httpStatusCode']);
        $this->assertSame('https://tracker.example.test/position?device=abc', $context['url']);
    }

    public function testFailureIsLoggedWithItsCause(): void
    {
        $this->testSourceAnswering(new MockResponse('{}', ['http_code' => 404]));

        $loggedEntries = $this->logger->cleanLogs();

        $this->assertSame('Geolocation source test of object "Car" on map "my_car": http_status', $loggedEntries[0][1]);
        $this->assertSame(404, $loggedEntries[0][2]['httpStatusCode']);
    }

    public function testNewObjectIsLoggedWithPlaceholderName(): void
    {
        $this->testSourceAnswering(new MockResponse('{"latitude": 1, "longitude": 2}'), objectName: null, queryParameters: []);

        $this->assertSame(
            'Geolocation source test of object "(nouvel objet)" on map "my_car": success',
            $this->logger->cleanLogs()[0][1],
        );
    }

    /**
     * @param array<mixed> $responseBody
     */
    private static function createJsonResponse(array $responseBody): MockResponse
    {
        return new MockResponse(json_encode($responseBody, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $queryParameters
     */
    private function testSourceAnswering(
        MockResponse $response,
        string $latitudeJsonPath = 'latitude',
        string $longitudeJsonPath = 'longitude',
        string $url = self::SOURCE_URL,
        array $queryParameters = ['device' => 'abc'],
        ?string $objectName = 'Car',
    ): GeolocationSourceTestResult {
        return $this->createTester(new MockHttpClient($response))->testSource(
            'my_car',
            $objectName,
            $url,
            $queryParameters,
            $latitudeJsonPath,
            $longitudeJsonPath,
        );
    }

    private function createTester(MockHttpClient $httpClient): GeolocationSourceTester
    {
        return new GeolocationSourceTester($httpClient, $this->logger, new Clock());
    }
}
