<?php

declare(strict_types=1);

namespace App\Security;

final class GeolocationSourceUrlRedactor
{
    private const int MAXIMUM_DISPLAYED_VALUE_LENGTH = 100;

    private const string MASKED_SECRET_VALUE = '[masqué]';

    public static function redactConfiguredUrlQueryString(string $configuredUrl): string
    {
        $queryStringPosition = strpos($configuredUrl, '?');

        return false === $queryStringPosition ? $configuredUrl : substr($configuredUrl, 0, $queryStringPosition) . '?[redacted]';
    }

    public static function redactRequestedUrlQueryStrings(string $httpClientMessage): string
    {
        // HttpClient encodes spaces and double quotes of the requested URL, but keeps single quotes as typed.
        return preg_replace('/\?[^\s"]+/', '?[redacted]', $httpClientMessage) ?? '';
    }

    /**
     * For reading, not for calling: values are not URL encoded and secret values are masked.
     *
     * @param array<string, mixed> $queryParameters
     */
    public static function describeRequestedUrl(string $configuredUrl, array $queryParameters): string
    {
        $redactedUrl = self::redactConfiguredUrlQueryString($configuredUrl);

        if ([] === $queryParameters) {
            return $redactedUrl;
        }

        $displayedParameters = [];
        foreach ($queryParameters as $key => $value) {
            $key = (string) $key;
            $displayedValue = SecretQueryParameterKey::isSecretParameter($key, $value)
                ? self::MASKED_SECRET_VALUE
                : self::truncateDisplayedValue(self::convertValueToText($value));
            $displayedParameters[] = $key . '=' . $displayedValue;
        }

        $separator = str_contains($redactedUrl, '?') ? '&' : '?';

        return $redactedUrl . $separator . implode('&', $displayedParameters);
    }

    private static function convertValueToText(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        $encodedValue = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return false === $encodedValue ? '' : $encodedValue;
    }

    private static function truncateDisplayedValue(string $text): string
    {
        if (mb_strlen($text) <= self::MAXIMUM_DISPLAYED_VALUE_LENGTH) {
            return $text;
        }

        return mb_substr($text, 0, self::MAXIMUM_DISPLAYED_VALUE_LENGTH) . '…';
    }
}
