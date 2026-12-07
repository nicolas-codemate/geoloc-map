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
use Throwable;

/**
 * Reads exception classes and AWS error codes only, never a message: SFTP and S3 messages can quote a host, a request URL or a server answer.
 */
final readonly class BackupDestinationFailureClassifier
{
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
     * For example "League\Flysystem\UnableToWriteFile < AsyncAws\Core\Exception\Http\ClientException; aws code AccessDenied".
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

        return $description;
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
