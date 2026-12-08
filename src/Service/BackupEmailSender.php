<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\BackupDestinationTimeBudgetSpentException;
use App\Exception\SmtpSendDeadlineReachedException;
use App\Mailer\SmtpSendDeadline;
use App\Model\BackupDestination;
use App\Model\BackupDestinationTimeBudget;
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
    // An administrator waits for the send after a save, whose run has a budget of 10 s, and for the test e-mail: one e-mail, from the connection to QUIT, must not last longer.
    private const int SEND_TIME_LIMIT_IN_SECONDS = 8;

    // MAILER_DSN has no timeout option: each connection and each read of the SMTP dialogue would wait for the PHP default, 60 s.
    private const int WAIT_TIME_LIMIT_IN_SECONDS = 8;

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
     * The scheduler and the command have no time budget: their e-mail has no total time limit, only each wait is limited.
     *
     * @throws MailerException
     * @throws BackupDestinationTimeBudgetSpentException when the end of the time budget stopped the e-mail
     */
    public function sendSnapshot(BackupDestination $destination, ConfigurationBackup $backup, string $encryptedContents, BackupDestinationTimeBudget $timeBudget): void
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

        $secondsLeftInTimeBudget = $timeBudget->findSecondsLeftAt($this->clock->now());
        if (null === $secondsLeftInTimeBudget) {
            $this->send($email, null);

            return;
        }

        try {
            $this->send($email, min(self::SEND_TIME_LIMIT_IN_SECONDS, $secondsLeftInTimeBudget));
        } catch (SmtpSendDeadlineReachedException $deadlineReachedException) {
            if ($secondsLeftInTimeBudget < self::SEND_TIME_LIMIT_IN_SECONDS) {
                throw new BackupDestinationTimeBudgetSpentException($timeBudget);
            }

            throw $deadlineReachedException;
        }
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

        $this->send($email, self::SEND_TIME_LIMIT_IN_SECONDS);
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
     * @param float|null $totalTimeLimitInSeconds null when only each wait is limited
     *
     * @throws MailerException
     */
    private function send(Email $email, ?float $totalTimeLimitInSeconds): void
    {
        $mailerTransport = ($this->mailerTransportProvider)();
        $sendAndCloseTheConnection = static function () use ($mailerTransport, $email): void {
            try {
                $mailerTransport->send($email);
            } finally {
                // The SMTP connection stays open otherwise, in the FrankenPHP worker.
                if ($mailerTransport instanceof Transports) {
                    $mailerTransport->close();
                }
            }
        };

        $previousSocketTimeout = ini_set('default_socket_timeout', (string) self::WAIT_TIME_LIMIT_IN_SECONDS);

        try {
            if (null === $totalTimeLimitInSeconds) {
                $sendAndCloseTheConnection();
            } else {
                $this->smtpSendDeadline->runWithin($totalTimeLimitInSeconds, $sendAndCloseTheConnection);
            }
        } finally {
            if (false !== $previousSocketTimeout) {
                ini_set('default_socket_timeout', $previousSocketTimeout);
            }
        }
    }
}
