<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\GeolocationSourceUrlRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GeolocationSourceUrlRedactorTest extends TestCase
{
    public function testConfiguredUrlWithoutQueryStringIsKept(): void
    {
        $this->assertSame(
            'https://example.test/position',
            GeolocationSourceUrlRedactor::redactConfiguredUrl('https://example.test/position'),
        );
    }

    public function testConfiguredUrlQueryStringIsRedacted(): void
    {
        $this->assertSame(
            'https://example.test/position?[redacted]',
            GeolocationSourceUrlRedactor::redactConfiguredUrl('https://example.test/position?apikey=SECRET-1'),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function configuredUrlWithUserNameAndPasswordProvider(): iterable
    {
        yield 'user name and password' => ['https://tracker:S3cretPass@example.test/position', 'https://[redacted]@example.test/position'];
        yield 'user name alone' => ['https://token-4f9a@example.test/position', 'https://[redacted]@example.test/position'];
        yield 'password containing an at sign' => ['https://tracker:S3cret@Pass@example.test/position', 'https://[redacted]@example.test/position'];
        yield 'port and query string' => ['http://tracker:S3cretPass@example.test:8080/position?apikey=SECRET-1', 'http://[redacted]@example.test:8080/position?[redacted]'];
        yield 'no path' => ['https://tracker:S3cretPass@example.test', 'https://[redacted]@example.test'];
    }

    #[DataProvider('configuredUrlWithUserNameAndPasswordProvider')]
    public function testConfiguredUrlUserNameAndPasswordAreRedacted(string $configuredUrl, string $expectedRedactedUrl): void
    {
        $this->assertSame($expectedRedactedUrl, GeolocationSourceUrlRedactor::redactConfiguredUrl($configuredUrl));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function configuredUrlWithAnAtSignOutsideTheHostProvider(): iterable
    {
        yield 'at sign in the path' => ['https://example.test/users/@me', 'https://example.test/users/@me'];
        yield 'at sign in the query string' => ['https://example.test/position?contact=me@example.test', 'https://example.test/position?[redacted]'];
    }

    #[DataProvider('configuredUrlWithAnAtSignOutsideTheHostProvider')]
    public function testAtSignAfterTheHostIsNotReadAsAUserName(string $configuredUrl, string $expectedRedactedUrl): void
    {
        $this->assertSame($expectedRedactedUrl, GeolocationSourceUrlRedactor::redactConfiguredUrl($configuredUrl));
    }

    public function testUserNameAndPasswordOfAUrlQuotedInAMessageAreRedacted(): void
    {
        $this->assertSame(
            'Malformed URL "https://[redacted]@example.test:99999/position".',
            GeolocationSourceUrlRedactor::redactRequestedUrls('Malformed URL "https://tracker:S3cretPass@example.test:99999/position".'),
        );
    }

    public function testRequestedUrlQueryStringsInAMessageAreRedacted(): void
    {
        $message = 'Could not resolve host for "https://example.test/p?apikey=SECRET-1&id=4" and \'https://other.test/q?token=SECRET-2\'';

        $redactedMessage = GeolocationSourceUrlRedactor::redactRequestedUrls($message);

        $this->assertStringNotContainsString('SECRET-1', $redactedMessage);
        $this->assertStringNotContainsString('SECRET-2', $redactedMessage);
        $this->assertStringContainsString('https://example.test/p?[redacted]', $redactedMessage);
    }

    public function testDescribedUrlWithoutParametersIsTheConfiguredUrl(): void
    {
        $this->assertSame(
            'https://example.test/position',
            GeolocationSourceUrlRedactor::describeRequestedUrl('https://example.test/position', []),
        );
    }

    public function testDescribedUrlListsParametersAndMasksSecrets(): void
    {
        $description = GeolocationSourceUrlRedactor::describeRequestedUrl(
            'https://example.test/position',
            ['device' => 'abc 12', 'apikey' => 'SECRET-1', 'limit' => 5, 'filters' => ['a' => 'b/c']],
        );

        $this->assertSame(
            'https://example.test/position?device=abc 12&apikey=[masqué]&limit=5&filters={"a":"b/c"}',
            $description,
        );
    }

    public function testDescribedUrlMasksANestedSecretInsideAnArrayValue(): void
    {
        $description = GeolocationSourceUrlRedactor::describeRequestedUrl(
            'https://example.test/position',
            ['filters' => ['api_key' => 'SECRET-1']],
        );

        $this->assertSame('https://example.test/position?filters=[masqué]', $description);
    }

    public function testDescribedUrlHidesTheUserNameAndPasswordOfTheConfiguredUrl(): void
    {
        $description = GeolocationSourceUrlRedactor::describeRequestedUrl(
            'https://tracker:S3cretPass@example.test/position',
            ['device' => 'abc'],
        );

        $this->assertSame('https://[redacted]@example.test/position?device=abc', $description);
    }

    public function testSecretValuesAreListedFromTheUrlAndFromTheSecretParameters(): void
    {
        $secretValues = GeolocationSourceUrlRedactor::listSecretQueryParameterValues(
            'https://example.test/position?format=json&access_token=SECRET-3',
            [
                'device' => 'abc',
                'apikey' => 'SECRET-1',
                'filters' => ['api_key' => 'SECRET-2', 'zone' => 'north'],
                'token' => 12345,
                'use_auth' => true,
                'password' => '',
            ],
        );

        $this->assertSame(['SECRET-3', 'SECRET-1', 'SECRET-2', 'north', '12345'], $secretValues);
    }

    public function testSecretValueIsAlsoListedAsItReadsInsideAJsonText(): void
    {
        $secretValues = GeolocationSourceUrlRedactor::listSecretQueryParameterValues(
            'https://example.test/position',
            ['apikey' => 'pa"ss\\word'],
        );

        $this->assertSame(['pa"ss\\word', 'pa\\"ss\\\\word'], $secretValues);
    }

    public function testSecretValuesAreMaskedInATextTheLongestFirst(): void
    {
        $maskedText = GeolocationSourceUrlRedactor::maskSecretValues(
            'first SECRET-1-EXTENDED then SECRET-1 and nothing else',
            ['SECRET-1', 'SECRET-1-EXTENDED'],
        );

        $this->assertSame('first [masqué] then [masqué] and nothing else', $maskedText);
    }

    public function testTextIsKeptWhenThereIsNoSecretValueToMask(): void
    {
        $this->assertSame('latitude, longitude', GeolocationSourceUrlRedactor::maskSecretValues('latitude, longitude', []));
    }

    public function testDescribedUrlKeepsARedactedConfiguredQueryStringBeforeTheParameters(): void
    {
        $description = GeolocationSourceUrlRedactor::describeRequestedUrl(
            'https://example.test/position?token=SECRET-1',
            ['device' => 'abc'],
        );

        $this->assertSame('https://example.test/position?[redacted]&device=abc', $description);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function longValueProvider(): iterable
    {
        yield 'exactly 100 characters' => [str_repeat('a', 100), str_repeat('a', 100)];
        yield '101 characters' => [str_repeat('a', 101), str_repeat('a', 100) . '…'];
        yield 'multibyte characters' => [str_repeat('é', 150), str_repeat('é', 100) . '…'];
    }

    #[DataProvider('longValueProvider')]
    public function testDescribedValuesAreCutAtOneHundredCharacters(string $value, string $expectedDisplayedValue): void
    {
        $description = GeolocationSourceUrlRedactor::describeRequestedUrl('https://example.test/p', ['note' => $value]);

        $this->assertSame('https://example.test/p?note=' . $expectedDisplayedValue, $description);
    }
}
