<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationFailure;
use App\Exception\BackupDestinationCheckFailedException;
use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\Core\Exception\Http\NetworkException;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use League\Flysystem\PhpseclibV3\UnableToLoadPrivateKey;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToWriteFile;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

/**
 * Reads exception classes, AWS error codes and SMTP codes only, never a message: SFTP, S3 and mailer messages can quote a host, a request URL or a server answer.
 * The one exception is the start of the message Symfony Mailer writes before the server answer, which names the codes it expected and so the SMTP command.
 */
final readonly class BackupDestinationFailureClassifier
{
    private const array SMTP_AUTHENTICATION_REFUSED_CODES = [530, 534, 535];

    // Symfony Mailer expects these codes after RCPT TO only: each backup e-mail has one recipient, so it is the only step that depends on the recipient.
    private const string SMTP_RECIPIENT_COMMAND_FAILURE_MESSAGE_START = 'Expected response code "250/251/252" ';

    public function classify(Throwable $throwable): BackupDestinationFailure
    {
        $exceptionChain = $this->listExceptionChain($throwable);

        foreach ($exceptionChain as $exception) {
            $recognisedFailure = $this->recogniseFailure($exception);
            if (null !== $recognisedFailure) {
                return $recognisedFailure;
            }
        }

        $deepestException = $exceptionChain[array_key_last($exceptionChain)];

        // The SFTP adapter throws these without a cause when the server refuses the operation, for example a write into a read-only directory or a full disk.
        if ($deepestException instanceof UnableToWriteFile
            || $deepestException instanceof UnableToDeleteFile
            || $deepestException instanceof UnableToCreateDirectory
        ) {
            return BackupDestinationFailure::PermissionDenied;
        }

        return BackupDestinationFailure::Unexpected;
    }

    /**
     * For example "League\Flysystem\UnableToWriteFile < AsyncAws\Core\Exception\Http\ClientException; aws code AccessDenied",
     * or "Symfony\Component\Mailer\Exception\TransportException; smtp code 535".
     */
    public function describeForLog(Throwable $throwable): string
    {
        $exceptionChain = $this->listExceptionChain($throwable);

        $exceptionClassNames = array_map(
            static fn (Throwable $exception): string => $exception::class,
            $exceptionChain,
        );
        $description = implode(' < ', $exceptionClassNames);

        $awsErrorCode = $this->findAwsErrorCode($exceptionChain);
        if (null !== $awsErrorCode) {
            $description .= '; aws code ' . $awsErrorCode;
        }

        $smtpCode = $this->findSmtpCode($exceptionChain);
        if (null !== $smtpCode) {
            $description .= '; smtp code ' . $smtpCode;
        }

        return $description;
    }

    /**
     * For example "recipient "a-typo@example.org" refused: recipient_rejected (...; smtp code 550)",
     * or null when the failure is not limited to this recipient and so stops the whole destination.
     */
    public function describeRecipientRefusalForLog(Throwable $throwable, string $recipientAddress): ?string
    {
        $failure = $this->classify($throwable);
        if (!$failure->concernsOneEmailRecipientOnly()) {
            return null;
        }

        return sprintf('recipient "%s" refused: %s (%s)', $recipientAddress, $failure->value, $this->describeForLog($throwable));
    }

    private function recogniseFailure(Throwable $exception): ?BackupDestinationFailure
    {
        if ($exception instanceof BackupDestinationCheckFailedException) {
            return $exception->failure;
        }

        if ($exception instanceof UnableToConnectToSftpHost || $exception instanceof NetworkException) {
            return BackupDestinationFailure::Unreachable;
        }

        if ($exception instanceof UnableToAuthenticate) {
            return BackupDestinationFailure::AuthenticationRefused;
        }

        if ($exception instanceof UnableToLoadPrivateKey) {
            return BackupDestinationFailure::PrivateKeyUnreadable;
        }

        if ($exception instanceof UnableToEstablishAuthenticityOfHost) {
            return BackupDestinationFailure::HostFingerprintMismatch;
        }

        if ($exception instanceof TransportExceptionInterface) {
            return $this->recogniseMailFailure($exception);
        }

        if ($exception instanceof HttpException) {
            return match ($exception->getAwsCode()) {
                'NoSuchBucket' => BackupDestinationFailure::BucketNotFound,
                'InvalidAccessKeyId', 'SignatureDoesNotMatch' => BackupDestinationFailure::AuthenticationRefused,
                'AccessDenied' => BackupDestinationFailure::PermissionDenied,
                default => null,
            };
        }

        return null;
    }

    private function recogniseMailFailure(TransportExceptionInterface $exception): ?BackupDestinationFailure
    {
        $smtpCode = $exception->getCode();

        if (in_array($smtpCode, self::SMTP_AUTHENTICATION_REFUSED_CODES, true)) {
            return BackupDestinationFailure::MailAuthenticationRefused;
        }

        if ($exception instanceof UnexpectedResponseException) {
            return $this->isPermanentRefusalOfTheRecipient($exception)
                ? BackupDestinationFailure::RecipientRejected
                : BackupDestinationFailure::MailRejected;
        }

        // Without a server answer: host not found, connection refused or timed out.
        if (0 === $smtpCode) {
            return BackupDestinationFailure::MailServerUnreachable;
        }

        return null;
    }

    /**
     * A temporary refusal (4xx), such as greylisting or a full mailbox, is not a wrong address: it stays a failure of the whole destination, tried again by the next run.
     */
    private function isPermanentRefusalOfTheRecipient(UnexpectedResponseException $exception): bool
    {
        $smtpCode = $exception->getCode();
        $isPermanentRefusal = $smtpCode >= 500 && $smtpCode <= 599;

        return $isPermanentRefusal && str_starts_with($exception->getMessage(), self::SMTP_RECIPIENT_COMMAND_FAILURE_MESSAGE_START);
    }

    /**
     * @param non-empty-list<Throwable> $exceptionChain
     */
    private function findSmtpCode(array $exceptionChain): ?int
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
    private function findAwsErrorCode(array $exceptionChain): ?string
    {
        foreach ($exceptionChain as $exception) {
            if ($exception instanceof HttpException && null !== $exception->getAwsCode()) {
                return $exception->getAwsCode();
            }
        }

        return null;
    }

    /**
     * @return non-empty-list<Throwable> the given throwable first, then each previous one
     */
    private function listExceptionChain(Throwable $throwable): array
    {
        $exceptionChain = [];
        $currentException = $throwable;

        while (null !== $currentException) {
            $exceptionChain[] = $currentException;
            $currentException = $currentException->getPrevious();
        }

        return $exceptionChain;
    }
}
