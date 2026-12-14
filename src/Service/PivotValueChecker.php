<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\PivotMessages;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class PivotValueChecker
{
    public function __construct(
        private ValidatorInterface $validator,
    ) {
    }

    /**
     * @return list<string>
     */
    public function listViolationMessages(mixed $value, Constraint $constraint): array
    {
        $violationMessages = [];

        foreach ($this->validator->validate($value, $constraint) as $violation) {
            $violationMessages[] = (string) $violation->getMessage();
        }

        return $violationMessages;
    }

    public function reportViolations(mixed $value, Constraint $constraint, string $path, PivotMessages $messages): bool
    {
        $violations = $this->validator->validate($value, $constraint);

        foreach ($violations as $violation) {
            $messages->addError($path, (string) $violation->getMessage(), $violation->getCode());
        }

        return 0 === count($violations);
    }

    /**
     * @param array<mixed> $values
     * @param list<string> $knownKeys
     */
    public function warnAboutUnknownKeys(array $values, array $knownKeys, string $path, PivotMessages $messages): void
    {
        foreach (array_keys($values) as $key) {
            if (in_array($key, $knownKeys, true)) {
                continue;
            }

            $messages->addWarning($path, sprintf('la clé « %s » est inconnue et sera ignorée.', $key));
        }
    }

    /**
     * A null value counts as missing, as in json mode.
     *
     * @param array<mixed> $values
     * @param list<string> $knownKeys
     *
     * @return array<string, mixed>
     */
    public static function keepKnownKeysWithAValue(array $values, array $knownKeys): array
    {
        return array_filter(
            $values,
            static fn(mixed $value, int|string $key): bool => null !== $value && in_array($key, $knownKeys, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * json_decode() gives an empty array for both {} and [], so an empty array passes as an empty object.
     */
    public static function isJsonObject(mixed $value): bool
    {
        return is_array($value) && ([] === $value || !array_is_list($value));
    }
}
