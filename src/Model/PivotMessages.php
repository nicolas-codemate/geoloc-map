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

    public const string VALUE_KEPT_AS_STORED_MESSAGE = "La valeur est conservée telle qu'elle est enregistrée, mais l'import la refuse : corrigez-la dans l'administration, en enregistrant la carte ou l'objet avec une valeur acceptée.";

    public const string BACKUP_HOLDING_A_KEPT_VALUE_IS_REFUSED_MESSAGE = "Toute sauvegarde qui contient cette valeur, y compris la sauvegarde « Initial » prise après l'import, est refusée par la restauration : téléchargez-la depuis « Sauvegardes », corrigez la valeur, puis importez le fichier depuis « Export et import ».";

    public const string VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE = "La valeur est importée telle que le mode json la servait : corrigez-la ensuite dans l'administration, en enregistrant la carte ou l'objet avec une valeur acceptée. " . self::BACKUP_HOLDING_A_KEPT_VALUE_IS_REFUSED_MESSAGE;

    /**
     * @var list<array{path: string, message: string, violationCode: ?string}>
     */
    private array $errors = [];

    /**
     * @var list<string>
     */
    private array $warnings = [];

    /**
     * @param string $consequenceOfAKeptValue what the tolerant reading says of a value it keeps although the import refuses it
     */
    public function __construct(
        public readonly string $consequenceOfAKeptValue = self::VALUE_KEPT_IN_JSON_MODE_MESSAGE,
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
            PivotReadingMode::Strict => $this->addErrorsWithCodes($path, $violationMessages, $violationCodes, $messageSuffix),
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
