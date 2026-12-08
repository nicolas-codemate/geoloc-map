<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\ThrowableLogDescriber;
use App\Tests\Unit\Service\BackupDestinationFailureClassifierTest;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToWriteFile;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use phpseclib3\Exception\UnableToConnectException;
use Symfony\Component\Mailer\Exception\TransportException;
use Throwable;

class ThrowableLogDescriberTest extends TestCase
{
    public function testDescribesTheClassChain(): void
    {
        $throwable = UnableToListContents::atLocation(
            '',
            false,
            UnableToConnectToSftpHost::atHostname('sftp.example.test', new UnableToConnectException('Cannot connect')),
        );

        $description = ThrowableLogDescriber::describe($throwable);

        $this->assertSame(
            'League\Flysystem\UnableToListContents < League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost < phpseclib3\Exception\UnableToConnectException',
            $description,
        );
    }

    public function testAddsTheAwsErrorCode(): void
    {
        $throwable = UnableToWriteFile::atLocation(
            '20261207-101500-000000-manual.json.enc',
            'refused',
            BackupDestinationFailureClassifierTest::createAwsClientException('AccessDenied', 403),
        );

        $description = ThrowableLogDescriber::describe($throwable);

        $this->assertSame(
            'League\Flysystem\UnableToWriteFile < AsyncAws\Core\Exception\Http\ClientException; aws code AccessDenied',
            $description,
        );
    }

    public function testAddsTheSmtpCodeAndNeverTheMessage(): void
    {
        $throwable = new TransportException('Failed to authenticate on SMTP server with username "mail-user" at smtp.secret-host.example', 535);

        $description = ThrowableLogDescriber::describe($throwable);

        $this->assertSame('Symfony\Component\Mailer\Exception\TransportException; smtp code 535', $description);
    }

    public function testAMailTransportExceptionWithoutCodeHasNoSmtpCode(): void
    {
        $description = ThrowableLogDescriber::describe(new TransportException('Connection could not be established'));

        $this->assertSame('Symfony\Component\Mailer\Exception\TransportException', $description);
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function throwableProvider(): iterable
    {
        foreach (BackupDestinationFailureClassifierTest::exceptionProvider() as $caseName => [$throwable]) {
            yield $caseName => [$throwable];
        }
    }

    #[DataProvider('throwableProvider')]
    public function testNeverContainsAMessage(Throwable $throwable): void
    {
        $secretInMessage = BackupDestinationFailureClassifierTest::SECRET_IN_MESSAGE;
        $secretInUrl = BackupDestinationFailureClassifierTest::SECRET_IN_URL;
        $throwableWithSecretMessage = new LogicException($secretInMessage . ' ' . $secretInUrl, 0, $throwable);

        $description = ThrowableLogDescriber::describe($throwableWithSecretMessage);

        $this->assertStringNotContainsString($secretInMessage, $description);
        $this->assertStringNotContainsString($secretInUrl, $description);
        $this->assertStringNotContainsString('sftp.example.test', $description);
        $this->assertStringNotContainsString('20261207-101500-000000-manual.json.enc', $description);
        $this->assertStringNotContainsString('broken', $description);
    }
}
