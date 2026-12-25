<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\BackupDestinationType;
use App\Enum\DocumentationSection;
use App\Exception\InvalidBackupEmailConfigurationException;
use App\Model\EmailConnectionSettings;
use App\Service\ConfiguredBackupEmailDestination;
use App\Tests\Support\ConfiguredBackupEmailDestinationBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfiguredBackupEmailDestinationTest extends TestCase
{
    private const string SENDER = 'geoloc-map@example.com';

    private const string MAILER_PASSWORD = 'Mailer-Pa55word';

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyRecipientsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces, commas and line breaks only' => [" \n, \t,\n"];
    }

    #[DataProvider('emptyRecipientsProvider')]
    public function testNoRecipientGivesNoDestinationWhateverTheSender(string $emptyRecipients): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build($emptyRecipients, 'not an address');

        $this->assertNull($configuredBackupEmailDestination->resolve(1));
    }

    public function testRecipientsAreSplitOnSpacesCommasAndLineBreaksThenLowercasedAndSorted(): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build("Zoe@Example.com, bob@example.com\nalice@example.com  carol@example.com,,", self::SENDER);

        $destination = $configuredBackupEmailDestination->resolve(1);

        $this->assertNotNull($destination);
        $this->assertSame(BackupDestinationType::Email, $destination->type);
        $this->assertSame('email://alice@example.com,bob@example.com,carol@example.com,zoe@example.com', $destination->describe());
        $this->assertSame('E-mail – alice@example.com, bob@example.com, carol@example.com, zoe@example.com', $destination->getFrenchLabel());

        $connectionSettings = $destination->connectionSettings;
        $this->assertInstanceOf(EmailConnectionSettings::class, $connectionSettings);
        $this->assertSame(['alice@example.com', 'bob@example.com', 'carol@example.com', 'zoe@example.com'], $connectionSettings->recipientAddresses);
        $this->assertSame(self::SENDER, $connectionSettings->senderAddress);
    }

    public function testTheSameRecipientsInAnotherOrderGiveTheSameDescription(): void
    {
        $firstDestination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com b@example.com', self::SENDER)->resolve(1);
        $secondDestination = ConfiguredBackupEmailDestinationBuilder::build('B@example.com,a@example.com', self::SENDER)->resolve(1);

        $this->assertNotNull($firstDestination);
        $this->assertNotNull($secondDestination);
        $this->assertSame($firstDestination->describe(), $secondDestination->describe());
    }

    public function testTheGivenPositionIsKept(): void
    {
        $destination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com', self::SENDER)->resolve(4);

        $this->assertNotNull($destination);
        $this->assertSame(4, $destination->position);
    }

    public function testTheSenderIsLowercasedAndTrimmed(): void
    {
        $destination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com', "  Geoloc-Map@Example.com \n")->resolve(1);

        $this->assertNotNull($destination);
        $this->assertInstanceOf(EmailConnectionSettings::class, $destination->connectionSettings);
        $this->assertSame('geoloc-map@example.com', $destination->connectionSettings->senderAddress);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function invalidRecipientsProvider(): iterable
    {
        yield 'no at sign' => ['a@example.com not-an-address-value', 2];
        yield 'no domain' => ['leaky@', 1];
        yield 'display name' => ['Leaky <leaky@example.com>', 1];
        yield 'display name without the closing sign' => ['a@example.com <leaky@example.com', 2];
        yield 'second address of a pair joined by a semicolon' => ['a@example.com;b@example.com', 1];
    }

    #[DataProvider('invalidRecipientsProvider')]
    public function testAnInvalidRecipientIsRefusedByRankWithoutQuotingIt(string $recipients, int $expectedRank): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build($recipients, self::SENDER);

        $refusalMessage = $this->resolveAndCatchRefusalMessage($configuredBackupEmailDestination);

        $this->assertStringStartsWith(sprintf('GEOLOC_BACKUP_EMAIL_RECIPIENTS: recipient %d is not a valid e-mail address.', $expectedRank), $refusalMessage);
        $this->assertStringNotContainsString('not-an-address-value', $refusalMessage);
        $this->assertStringNotContainsString('leaky', $refusalMessage);
        $this->assertStringContainsString(DocumentationSection::BackupByEmail->pointer(), $refusalMessage);
    }

    public function testARepeatedRecipientIsRefusedAfterLowercasing(): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com b@example.com A@Example.com', self::SENDER);

        $refusalMessage = $this->resolveAndCatchRefusalMessage($configuredBackupEmailDestination);

        $this->assertStringStartsWith('GEOLOC_BACKUP_EMAIL_RECIPIENTS: recipient 3 is already given earlier in the list.', $refusalMessage);
        $this->assertStringNotContainsString('a@example.com', $refusalMessage);
    }

    public function testAMissingSenderIsRefusedWhenRecipientsAreSet(): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com', "  \n");

        $refusalMessage = $this->resolveAndCatchRefusalMessage($configuredBackupEmailDestination);

        $this->assertStringStartsWith('GEOLOC_BACKUP_EMAIL_SENDER: it is empty while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set.', $refusalMessage);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidSenderProvider(): iterable
    {
        yield 'no at sign' => ['leaky-sender'];
        yield 'display name' => ['Leaky Sender <leaky-sender@example.com>'];
        yield 'two addresses' => ['leaky-sender@example.com b@example.com'];
    }

    #[DataProvider('invalidSenderProvider')]
    public function testAnInvalidSenderIsRefusedWithoutQuotingIt(string $invalidSender): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com', $invalidSender);

        $refusalMessage = $this->resolveAndCatchRefusalMessage($configuredBackupEmailDestination);

        $this->assertStringStartsWith('GEOLOC_BACKUP_EMAIL_SENDER: it is not a valid e-mail address.', $refusalMessage);
        $this->assertStringNotContainsString('leaky-sender', $refusalMessage);
    }

    public function testMailerTransportCheckDoesNothingWithoutRecipients(): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build('', '', 'null://null');

        $configuredBackupEmailDestination->assertMailerTransportIsUsable();

        $this->addToAssertionCount(1);
    }

    public function testMailerTransportCheckRefusesADsnThatSendsNothing(): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com', self::SENDER, 'null://null');

        $this->expectException(InvalidBackupEmailConfigurationException::class);
        $this->expectExceptionMessageMatches('/\A[^\n]+\z/');
        $this->expectExceptionMessage('MAILER_DSN: it sends no mail ("null://null" is the default value) while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set.');

        $configuredBackupEmailDestination->assertMailerTransportIsUsable();
    }

    public function testMailerTransportCheckRefusesAnInvalidDsnWithoutQuotingIt(): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com', self::SENDER, 'unknownscheme://mail-user:' . self::MAILER_PASSWORD . '@leaky-smtp.invalid');

        try {
            $configuredBackupEmailDestination->assertMailerTransportIsUsable();
        } catch (InvalidBackupEmailConfigurationException $refusal) {
            $this->assertStringStartsWith('MAILER_DSN: it is not a valid mailer DSN.', $refusal->getMessage());
            $this->assertStringNotContainsString(self::MAILER_PASSWORD, $refusal->getMessage());
            $this->assertStringNotContainsString('leaky-smtp', $refusal->getMessage());

            return;
        }

        $this->fail('The unknown mailer scheme was accepted.');
    }

    public function testMailerTransportCheckAcceptsAnSmtpDsnWithoutConnecting(): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com', self::SENDER, 'smtp://mail-user:' . self::MAILER_PASSWORD . '@smtp.invalid:587');

        $configuredBackupEmailDestination->assertMailerTransportIsUsable();

        $this->addToAssertionCount(1);
    }

    private function resolveAndCatchRefusalMessage(ConfiguredBackupEmailDestination $configuredBackupEmailDestination): string
    {
        try {
            $configuredBackupEmailDestination->resolve(1);
        } catch (InvalidBackupEmailConfigurationException $refusal) {
            $this->assertStringNotContainsString("\n", $refusal->getMessage());

            return $refusal->getMessage();
        }

        $this->fail('The configured e-mail destination was accepted.');
    }
}
