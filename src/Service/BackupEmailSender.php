<?php

declare(strict_types=1);

namespace App\Service;

use App\Mailer\SmtpSendDeadline;
use App\Model\BackupDestination;
use App\Model\BackupDestinationTimeBudget;
use App\Model\ConfigurationBackup;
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
    // Applies to every e-mail, from the connection to QUIT, and stays under the 10 s budget of the send after a save.
    private const int SEND_TIME_LIMIT_IN_SECONDS = 8;

    /**
     * @param Closure(): TransportInterface $mailerTransportProvider called at each send, so an invalid MAILER_DSN fails the e-mail destination only
     */
    public function __construct(
        #[AutowireServiceClosure('mailer.default_transport')]
        private Closure $mailerTransportProvider,
        private BackupEmailInstanceName $backupEmailInstanceName,
        private ConfigurationBackupStore $configurationBackupStore,
        private ClockInterface $clock,
        private SmtpSendDeadline $smtpSendDeadline,
    ) {
    }

    /**
     * The e-mail also stops when the time budget of the run is spent, and fails like an e-mail stopped after its own time limit.
     *
     * @throws MailerException
     */
    public function sendSnapshot(BackupDestination $destination, string $recipientAddress, ConfigurationBackup $backup, string $encryptedContents, BackupDestinationTimeBudget $timeBudget): void
    {
        $timeZone = $this->clock->now()->getTimezone();
        $instanceName = $this->backupEmailInstanceName->resolve();
        $backupFileName = $this->configurationBackupStore->buildBackupFileName($backup->id);
        $createdAt = $backup->formatCreatedAt($timeZone);

        $bodyLines = [
            'Une nouvelle sauvegarde de la configuration a été créée.',
            '',
            'Instance : ' . $instanceName,
            sprintf('Date : %s (%s)', $createdAt, $timeZone->getName()),
            'Motif : ' . $backup->reason->getFrenchLabel(),
            'Cartes : ' . $backup->mapCount,
            '',
            sprintf(
                'La pièce jointe %s est chiffrée. Pour la restaurer, utilisez « Restaurer depuis un fichier » sur la page « Sauvegardes » de l\'administration, '
                . 'sur une instance qui utilise la même clé de chiffrement (GEOLOC_ENCRYPTION_KEY) que celle-ci. Sans cette clé, la sauvegarde ne peut pas être restaurée.',
                $backupFileName,
            ),
        ];

        $email = $this->createEmailTo($destination, $recipientAddress)
            ->subject(sprintf('Sauvegarde geoloc-map – %s – %s', $instanceName, $createdAt))
            ->text(implode("\n", $bodyLines) . "\n")
            ->attach($encryptedContents, $backupFileName, 'application/octet-stream');

        $secondsLeftInTimeBudget = $timeBudget->findSecondsLeftAt($this->clock->now());
        $sendTimeLimitInSeconds = null === $secondsLeftInTimeBudget
            ? self::SEND_TIME_LIMIT_IN_SECONDS
            : min(self::SEND_TIME_LIMIT_IN_SECONDS, $secondsLeftInTimeBudget);

        $this->send($email, $sendTimeLimitInSeconds);
    }

    /**
     * @throws MailerException
     */
    public function sendTestEmail(BackupDestination $destination, string $recipientAddress): void
    {
        $instanceName = $this->backupEmailInstanceName->resolve();

        $bodyLines = [
            'Ceci est un e-mail de test, envoyé depuis la page « Sauvegardes » de l\'administration de geoloc-map.',
            '',
            'Instance : ' . $instanceName,
            '',
            'Si vous le recevez, les prochaines sauvegardes de la configuration arriveront à cette adresse, chacune dans un e-mail avec la sauvegarde chiffrée en pièce jointe.',
        ];

        $email = $this->createEmailTo($destination, $recipientAddress)
            ->subject(sprintf('Test de l\'envoi des sauvegardes geoloc-map – %s', $instanceName))
            ->text(implode("\n", $bodyLines) . "\n");

        $this->send($email, self::SEND_TIME_LIMIT_IN_SECONDS);
    }

    private function createEmailTo(BackupDestination $destination, string $recipientAddress): Email
    {
        $connectionSettings = $destination->connectionSettings;
        if (!$connectionSettings instanceof EmailConnectionSettings) {
            throw new LogicException('Only an e-mail destination receives backup e-mails.');
        }

        if (!in_array($recipientAddress, $connectionSettings->recipientAddresses, true)) {
            throw new LogicException('Only a recipient of the e-mail destination receives its backup e-mails.');
        }

        return (new Email())
            ->from($connectionSettings->senderAddress)
            ->to($recipientAddress);
    }

    /**
     * @throws MailerException
     */
    private function send(Email $email, float $totalTimeLimitInSeconds): void
    {
        $mailerTransport = ($this->mailerTransportProvider)();

        $this->smtpSendDeadline->runWithin($totalTimeLimitInSeconds, static function () use ($mailerTransport, $email): void {
            try {
                $mailerTransport->send($email);
            } finally {
                // The SMTP connection stays open otherwise, in the FrankenPHP worker.
                if ($mailerTransport instanceof Transports) {
                    $mailerTransport->close();
                }
            }
        });
    }
}
