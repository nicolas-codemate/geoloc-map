<?php

declare(strict_types=1);

namespace App\Security;

use AsyncAws\Core\Exception\Http\HttpException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Describes an exception for a log from its classes, AWS error code and SMTP code only, never from a message: third-party messages can quote a host, a request URL, a query parameter or a SQL parameter.
 */
final class ThrowableLogDescriber
{
    /**
     * For example "League\Flysystem\UnableToWriteFile < AsyncAws\Core\Exception\Http\ClientException; aws code AccessDenied",
     * or "Symfony\Component\Mailer\Exception\TransportException; smtp code 535".
     */
    public static function describe(Throwable $throwable): string
    {
        $exceptionChain = self::listExceptionChain($throwable);

        $exceptionClassNames = array_map(
            static fn (Throwable $exception): string => $exception::class,
            $exceptionChain,
        );
        $description = implode(' < ', $exceptionClassNames);

        $awsErrorCode = self::findAwsErrorCode($exceptionChain);
        if (null !== $awsErrorCode) {
            $description .= '; aws code ' . $awsErrorCode;
        }

        $smtpCode = self::findSmtpCode($exceptionChain);
        if (null !== $smtpCode) {
            $description .= '; smtp code ' . $smtpCode;
        }

        return $description;
    }

    /**
     * @return non-empty-list<Throwable> the given throwable first, then each previous one
     */
    public static function listExceptionChain(Throwable $throwable): array
    {
        $exceptionChain = [];
        $currentException = $throwable;

        while (null !== $currentException) {
            $exceptionChain[] = $currentException;
            $currentException = $currentException->getPrevious();
        }

        return $exceptionChain;
    }

    /**
     * @param non-empty-list<Throwable> $exceptionChain
     */
    private static function findSmtpCode(array $exceptionChain): ?int
    {
        foreach ($exceptionChain as $exception) {
            if ($exception instanceof TransportExceptionInterface && 0 !== $exception->getCode()) {
                return $exception->getCode();
            }
        }

        return null;
    }

    /**
     * @param non-empty-list<Throwable> $exceptionChain
     */
    private static function findAwsErrorCode(array $exceptionChain): ?string
    {
        foreach ($exceptionChain as $exception) {
            if ($exception instanceof HttpException && null !== $exception->getAwsCode()) {
                return $exception->getAwsCode();
            }
        }

        return null;
    }
}
