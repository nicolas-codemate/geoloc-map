<?php

declare(strict_types=1);

namespace App\Security;

final class GeolocationSourceUrlRedactor
{
    private const int MAXIMUM_DISPLAYED_VALUE_LENGTH = 100;

    private const string MASKED_SECRET_VALUE = '[masqué]';

    // HttpClient sends the user name and password written before the host as basic authentication.
    private const string USER_NAME_AND_PASSWORD_PATTERN = '#([a-z][a-z0-9+.-]*://)[^/?\#\s"]*@#i';

    public static function redactConfiguredUrl(string $configuredUrl): string
    {
        $urlWithoutUserNameAndPassword = self::redactUserNameAndPassword($configuredUrl);
        $queryStringPosition = strpos($urlWithoutUserNameAndPassword, '?');

        return false === $queryStringPosition
            ? $urlWithoutUserNameAndPassword
            : substr($urlWithoutUserNameAndPassword, 0, $queryStringPosition) . '?[redacted]';
    }

    public static function redactRequestedUrls(string $httpClientMessage): string
    {
        // HttpClient encodes spaces and double quotes of the requested URL, but keeps single quotes as typed.
        $messageWithoutQueryStrings = preg_replace('/\?[^\s"]+/', '?[redacted]', $httpClientMessage) ?? '';

        return self::redactUserNameAndPassword($messageWithoutQueryStrings);
    }

    /**
     * For reading, not for calling: values are not URL encoded and secret values are masked.
     *
     * @param array<string, mixed> $queryParameters
     */
    public static function describeRequestedUrl(string $configuredUrl, array $queryParameters): string
    {
        $redactedUrl = self::redactConfiguredUrl($configuredUrl);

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

    /**
     * Lists the values a source could echo in its response: those of the secret parameters, as sent and as they read
     * inside a JSON text.
     *
     * @param array<string, mixed> $queryParameters
     *
     * @return list<string>
     */
    public static function listSecretQueryParameterValues(string $configuredUrl, array $queryParameters): array
    {
        parse_str((string) parse_url($configuredUrl, PHP_URL_QUERY), $queryParametersWrittenInTheUrl);

        $secretValues = [];
        foreach ([$queryParametersWrittenInTheUrl, $queryParameters] as $sentQueryParameters) {
            foreach ($sentQueryParameters as $key => $value) {
                if (!SecretQueryParameterKey::isSecretParameter((string) $key, $value)) {
                    continue;
                }

                foreach (self::listTextValuesInside($value) as $secretValue) {
                    $secretValues[] = $secretValue;
                    $secretValues[] = self::escapeAsInsideJsonText($secretValue);
                }
            }
        }

        return array_values(array_unique(array_filter(
            $secretValues,
            static fn (string $secretValue): bool => '' !== $secretValue,
        )));
    }

    /**
     * @param list<string> $secretValues
     */
    public static function maskSecretValues(string $text, array $secretValues): string
    {
        return strtr($text, array_fill_keys($secretValues, self::MASKED_SECRET_VALUE));
    }

    private static function redactUserNameAndPassword(string $text): string
    {
        return preg_replace(self::USER_NAME_AND_PASSWORD_PATTERN, '$1[redacted]@', $text) ?? '';
    }

    /**
     * @return list<string>
     */
    private static function listTextValuesInside(mixed $value): array
    {
        if (is_string($value) || is_int($value)) {
            return [(string) $value];
        }

        if (!is_array($value)) {
            return [];
        }

        $textValues = [];
        foreach ($value as $nestedValue) {
            $textValues = [...$textValues, ...self::listTextValuesInside($nestedValue)];
        }

        return $textValues;
    }

    private static function escapeAsInsideJsonText(string $text): string
    {
        $jsonText = json_encode($text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return false === $jsonText ? $text : substr($jsonText, 1, -1);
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
