<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\PivotReadingMode;

/**
 * Collects the errors and warnings of one reading of GEOLOC_OBJECTS, each one prefixed with the path of its value.
 */
final class PivotMessages
{
    public const string VALUE_KEPT_IN_JSON_MODE_MESSAGE = "La valeur est conservée en mode json, mais l'import la refuse.";

    /**
     * @var list<array{path: string, message: string, violationCode: ?string}>
     */
    private array $errors = [];

    /**
     * @var list<string>
     */
    private array $warnings = [];

    public function addError(string $path, string $message, ?string $violationCode = null): void
    {
        $this->errors[] = ['path' => $path, 'message' => $message, 'violationCode' => $violationCode];
    }

    public function addWarning(string $path, string $message): void
    {
        $this->warnings[] = self::formatMessage($path, $message);
    }

    public function addErrorOrWarning(PivotReadingMode $readingMode, string $path, string $message, string $consequenceWhenTolerant): void
    {
        match ($readingMode) {
            PivotReadingMode::Strict => $this->addError($path, $message),
            PivotReadingMode::Tolerant => $this->addWarning($path, $message . ' ' . $consequenceWhenTolerant),
        };
    }

    public function appendWarningsFrom(self $source): void
    {
        foreach ($source->warnings as $warning) {
            $this->warnings[] = $warning;
        }
    }

    public function appendErrorsAsWarnings(self $source, string $consequence): void
    {
        foreach ($source->getErrors() as $error) {
            $this->warnings[] = $error . ' ' . $consequence;
        }
    }

    /**
     * @return list<string> the messages removed, without their path
     */
    public function removeErrorsWithViolationCode(string $path, string $violationCode): array
    {
        $removedMessages = [];
        $keptErrors = [];

        foreach ($this->errors as $error) {
            if ($error['path'] === $path && $error['violationCode'] === $violationCode) {
                $removedMessages[] = $error['message'];

                continue;
            }

            $keptErrors[] = $error;
        }

        $this->errors = $keptErrors;

        return $removedMessages;
    }

    public function hasErrors(): bool
    {
        return [] !== $this->errors;
    }

    /**
     * @return list<string>
     */
    public function getErrors(): array
    {
        return array_map(
            static fn(array $error): string => self::formatMessage($error['path'], $error['message']),
            $this->errors,
        );
    }

    /**
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    public static function formatMessage(string $path, string $message): string
    {
        return sprintf('%s : %s', $path, $message);
    }
}
