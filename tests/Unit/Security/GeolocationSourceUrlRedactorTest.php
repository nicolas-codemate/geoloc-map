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
            GeolocationSourceUrlRedactor::redactConfiguredUrlQueryString('https://example.test/position'),
        );
    }

    public function testConfiguredUrlQueryStringIsRedacted(): void
    {
        $this->assertSame(
            'https://example.test/position?[redacted]',
            GeolocationSourceUrlRedactor::redactConfiguredUrlQueryString('https://example.test/position?apikey=SECRET-1'),
        );
    }

    public function testRequestedUrlQueryStringsInAMessageAreRedacted(): void
    {
        $message = 'Could not resolve host for "https://example.test/p?apikey=SECRET-1&id=4" and \'https://other.test/q?token=SECRET-2\'';

        $redactedMessage = GeolocationSourceUrlRedactor::redactRequestedUrlQueryStrings($message);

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
