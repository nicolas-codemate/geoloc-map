<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationType;
use App\Exception\InvalidBackupEmailConfigurationException;
use App\Model\BackupDestination;
use App\Model\EmailConnectionSettings;
use LogicException;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;

/**
 * Inject it through a service closure: the variables are then resolved, and checked, in database mode only.
 */
final readonly class ConfiguredBackupEmailDestination
{
    public function __construct(
        #[Autowire(env: 'GEOLOC_BACKUP_EMAIL_RECIPIENTS')]
        private string $configuredRecipients,
        #[Autowire(env: 'GEOLOC_BACKUP_EMAIL_SENDER')]
        private string $configuredSender,
        #[Autowire(env: 'MAILER_DSN')]
        #[SensitiveParameter]
        private string $mailerDsn,
        #[Autowire(service: 'mailer.transport_factory')]
        private Transport $mailerTransportFactory,
    ) {
    }

    /**
     * @return BackupDestination|null null when no recipient is configured: the destination is then inactive
     *
     * @throws InvalidBackupEmailConfigurationException
     */
    public function resolve(int $position): ?BackupDestination
    {
        $recipientAddresses = $this->parseRecipientAddresses();
        if ([] === $recipientAddresses) {
            return null;
        }

        $senderAddress = $this->parseSenderAddress();

        return new BackupDestination(
            position: $position,
            type: BackupDestinationType::Email,
            displayedHost: implode(',', $recipientAddresses),
            displayedPath: '',
            connectionSettings: new EmailConnectionSettings($recipientAddresses, $senderAddress),
        );
    }

    /**
     * @throws InvalidBackupEmailConfigurationException when recipients are set and MAILER_DSN cannot send a mail
     */
    public function assertMailerTransportIsUsable(): void
    {
        if ([] === $this->parseRecipientAddresses()) {
            return;
        }

        try {
            $mailerTransport = $this->mailerTransportFactory->fromString($this->mailerDsn);
        } catch (MailerException) {
            throw InvalidBackupEmailConfigurationException::invalidMailerDsn();
        }

        if ($mailerTransport instanceof NullTransport) {
            throw InvalidBackupEmailConfigurationException::mailerDsnSendsNothing();
        }
    }

    /**
     * @return list<string> lowercased and sorted
     *
     * @throws InvalidBackupEmailConfigurationException
     */
    private function parseRecipientAddresses(): array
    {
        $configuredAddresses = preg_split('/[\s,]+/', $this->configuredRecipients, -1, PREG_SPLIT_NO_EMPTY);
        if (false === $configuredAddresses) {
            throw new LogicException('GEOLOC_BACKUP_EMAIL_RECIPIENTS cannot be split into addresses.');
        }

        $recipientAddresses = [];
        foreach ($configuredAddresses as $addressIndex => $configuredAddress) {
            $rank = $addressIndex + 1;
            $recipientAddress = $this->parseBareAddress($configuredAddress) ?? throw InvalidBackupEmailConfigurationException::invalidRecipient($rank);

            if (in_array($recipientAddress, $recipientAddresses, true)) {
                throw InvalidBackupEmailConfigurationException::repeatedRecipient($rank);
            }

            $recipientAddresses[] = $recipientAddress;
        }

        sort($recipientAddresses);

        return $recipientAddresses;
    }

    /**
     * @throws InvalidBackupEmailConfigurationException
     */
    private function parseSenderAddress(): string
    {
        $trimmedSender = trim($this->configuredSender);
        if ('' === $trimmedSender) {
            throw InvalidBackupEmailConfigurationException::missingSender();
        }

        return $this->parseBareAddress($trimmedSender) ?? throw InvalidBackupEmailConfigurationException::invalidSender();
    }

    /**
     * @return string|null the lowercased address, or null when the value is not an address alone ("Name <a@x.fr>" is refused)
     */
    private function parseBareAddress(string $value): ?string
    {
        if (str_contains($value, '<') || str_contains($value, '>')) {
            return null;
        }

        try {
            return strtolower((new Address($value))->getAddress());
        } catch (MimeException) {
            return null;
        }
    }
}
