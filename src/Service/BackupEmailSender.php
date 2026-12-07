<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\BackupDestination;
use App\Model\EmailConnectionSettings;
use Closure;
use LogicException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\Email;

/**
 * Sends the backup e-mails through the mailer transport itself, never through MailerInterface: with Messenger installed, MailerInterface would queue the message
 * and wrap its failure, while a destination needs the transport exception at once.
 */
final readonly class BackupEmailSender
{
    // A run after a response has a budget of 10 s: one connection or one read of the SMTP dialogue must not last longer.
    private const int SOCKET_TIMEOUT_IN_SECONDS = 8;

    /**
     * @param Closure(): TransportInterface $mailerTransportProvider called at each send, so an invalid MAILER_DSN fails the e-mail destination only
     */
    public function __construct(
        #[AutowireServiceClosure('mailer.default_transport')]
        private Closure $mailerTransportProvider,
        private BackupEmailInstanceName $backupEmailInstanceName,
        private ConfigurationBackupStore $configurationBackupStore,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws MailerException
     */
    public function sendSnapshot(BackupDestination $destination, ConfigurationBackup $backup, string $encryptedContents): void
    {
        $timeZone = $this->clock->now()->getTimezone();
        $instanceName = $this->backupEmailInstanceName->resolve();
        $backupFileName = $this->configurationBackupStore->buildBackupFileName($backup->id);
        $createdAt = $backup->formatCreatedAt($timeZone);

        $bodyLines = [
            'Une nouvelle sauvegarde de la configuration a été créée.',
            '',
            'Instance : ' . $instanceName,
            sprintf('Date : %s (%s)', $createdAt, $timeZone->getName()),
            'Motif : ' . $backup->reason->getFrenchLabel(),
            'Cartes : ' . $backup->mapCount,
            '',
            sprintf(
                'La pièce jointe %s est chiffrée. Pour la restaurer, utilisez « Restaurer depuis un fichier » sur la page « Sauvegardes » de l\'administration, '
                . 'sur une instance qui utilise la même clé de chiffrement (GEOLOC_ENCRYPTION_KEY) que celle-ci. Sans cette clé, la sauvegarde ne peut pas être restaurée.',
                $backupFileName,
            ),
        ];

        $email = $this->createEmailTo($destination)
            ->subject(sprintf('Sauvegarde geoloc-map – %s – %s', $instanceName, $createdAt))
            ->text(implode("\n", $bodyLines) . "\n")
            ->attach($encryptedContents, $backupFileName, 'application/octet-stream');

        $this->send($email);
    }

    /**
     * @throws MailerException
     */
    public function sendTestEmail(BackupDestination $destination): void
    {
        $instanceName = $this->backupEmailInstanceName->resolve();

        $bodyLines = [
            'Ceci est un e-mail de test, envoyé depuis la page « Sauvegardes » de l\'administration de geoloc-map.',
            '',
            'Instance : ' . $instanceName,
            '',
            'Si vous le recevez, les prochaines sauvegardes de la configuration arriveront à ces destinataires, chacune dans un e-mail avec la sauvegarde chiffrée en pièce jointe.',
        ];

        $email = $this->createEmailTo($destination)
            ->subject(sprintf('Test de l\'envoi des sauvegardes geoloc-map – %s', $instanceName))
            ->text(implode("\n", $bodyLines) . "\n");

        $this->send($email);
    }

    private function createEmailTo(BackupDestination $destination): Email
    {
        $connectionSettings = $destination->connectionSettings;
        if (!$connectionSettings instanceof EmailConnectionSettings) {
            throw new LogicException('Only an e-mail destination receives backup e-mails.');
        }

        return (new Email())
            ->from($connectionSettings->senderAddress)
            ->to(...$connectionSettings->recipientAddresses);
    }

    /**
     * @throws MailerException
     */
    private function send(Email $email): void
    {
        $mailerTransport = ($this->mailerTransportProvider)();

        // MAILER_DSN has no timeout option: an SMTP connection reads the PHP default, 60 s.
        $previousSocketTimeout = ini_set('default_socket_timeout', (string) self::SOCKET_TIMEOUT_IN_SECONDS);

        try {
            $mailerTransport->send($email);
        } finally {
            if (false !== $previousSocketTimeout) {
                ini_set('default_socket_timeout', $previousSocketTimeout);
            }

            // The SMTP connection stays open otherwise, in the FrankenPHP worker.
            if ($mailerTransport instanceof Transports) {
                $mailerTransport->close();
            }
        }
    }
}
