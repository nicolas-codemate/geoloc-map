<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\PivotKeptValueContext;
use App\Enum\PivotReadingMode;

/**
 * Collects the errors and warnings of one reading of GEOLOC_OBJECTS, each one prefixed with the path of its value.
 */
final class PivotMessages
{
    public const string VALUE_KEPT_IN_JSON_MODE_MESSAGE = "La valeur est conservée en mode json, mais l'import la refuse.";

    public const string VALUE_KEPT_AS_STORED_MESSAGE = "La valeur est conservée telle qu'elle est enregistrée, mais l'import la refuse : corrigez-la dans l'administration, en enregistrant la carte ou l'objet avec une valeur acceptée.";

    public const string VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE = "La valeur est importée telle que le mode json la servait : corrigez-la ensuite dans l'administration, en enregistrant la carte ou l'objet avec une valeur acceptée.";

    public const string VALUE_RESTORED_AS_STORED_MESSAGE = "La valeur est restaurée telle qu'elle était enregistrée : corrigez-la ensuite dans l'administration, en enregistrant la carte ou l'objet avec une valeur acceptée.";

    public const string MAP_NAME_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE = "Le nom « %s » est importé tel que le mode json le servait, avec la même adresse publique : renommer la carte dans l'administration change cette adresse.";

    public const string MAP_NAME_RESTORED_AS_STORED_MESSAGE = "Le nom « %s » est restauré tel qu'il était enregistré, avec la même adresse publique : renommer la carte dans l'administration change cette adresse.";

    /**
     * @var list<array{path: string, message: string, violationCode: ?string}>
     */
    private array $errors = [];

    /**
     * @var list<string>
     */
    private array $warnings = [];

    public function __construct(
        public readonly PivotKeptValueContext $keptValueContext = PivotKeptValueContext::JsonModeLog,
    ) {
    }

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
        $this->addViolations($readingMode, $path, [$message], $consequenceWhenTolerant);
    }

    /**
     * The strict reading reports one error per violation, the tolerant reading one warning that joins the violations
     * and states the consequence.
     *
     * @param list<string> $violationMessages
     * @param list<?string> $violationCodes the code of each violation, in the order of the messages
     */
    public function addViolations(
        PivotReadingMode $readingMode,
        string $path,
        array $violationMessages,
        string $consequenceWhenTolerant,
        array $violationCodes = [],
        string $messageSuffix = '',
    ): void {
        if ([] === $violationMessages) {
            return;
        }

        match ($readingMode) {
            PivotReadingMode::Strict, PivotReadingMode::StrictKeepingJsonModeValues => $this->addErrorsWithCodes($path, $violationMessages, $violationCodes, $messageSuffix),
            PivotReadingMode::Tolerant => $this->addWarning($path, implode(' ', $violationMessages) . $messageSuffix . ' ' . $consequenceWhenTolerant),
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

    /**
     * @param list<string> $violationMessages
     * @param list<?string> $violationCodes
     */
    private function addErrorsWithCodes(string $path, array $violationMessages, array $violationCodes, string $messageSuffix): void
    {
        foreach ($violationMessages as $violationIndex => $violationMessage) {
            $this->addError($path, $violationMessage . $messageSuffix, $violationCodes[$violationIndex] ?? null);
        }
    }

    public static function formatMessage(string $path, string $message): string
    {
        return sprintf('%s : %s', $path, $message);
    }
}
