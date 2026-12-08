<?php

declare(strict_types=1);

namespace App\Mailer;

use LogicException;
use Monolog\Attribute\WithMonologChannel;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Lets the vendor factory read and validate the DSN, then rebuilds the SMTP transport on a stream bound by SmtpSendDeadline.
 */
#[AsDecorator('mailer.transport_factory.smtp')]
#[WithMonologChannel('mailer')]
final readonly class DeadlineBoundEsmtpTransportFactory implements TransportFactoryInterface
{
    public function __construct(
        #[AutowireDecorated]
        private TransportFactoryInterface $vendorSmtpTransportFactory,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface $logger,
        private SmtpSendDeadline $smtpSendDeadline,
    ) {
    }

    public function supports(Dsn $dsn): bool
    {
        return $this->vendorSmtpTransportFactory->supports($dsn);
    }

    public function create(Dsn $dsn): TransportInterface
    {
        $vendorTransport = $this->vendorSmtpTransportFactory->create($dsn);
        if (!$vendorTransport instanceof EsmtpTransport) {
            throw new LogicException('The SMTP transport factory of Symfony Mailer no longer builds an EsmtpTransport.');
        }

        $vendorStream = $vendorTransport->getStream();
        if (!$vendorStream instanceof SocketStream) {
            throw new LogicException('The SMTP transport of Symfony Mailer no longer uses a SocketStream.');
        }

        $deadlineBoundTransport = new EsmtpTransport(
            $vendorStream->getHost(),
            $vendorStream->getPort(),
            $vendorStream->isTLS(),
            $this->eventDispatcher,
            $this->logger,
            new DeadlineBoundSocketStream($vendorStream, $this->smtpSendDeadline),
        );
        $deadlineBoundTransport->setAutoTls($vendorTransport->isAutoTls());
        $deadlineBoundTransport->setRequireTls($vendorTransport->isTlsRequired());
        $deadlineBoundTransport->setUsername($vendorTransport->getUsername());
        $deadlineBoundTransport->setPassword($vendorTransport->getPassword());
        $deadlineBoundTransport->setLocalDomain($vendorTransport->getLocalDomain());

        $maxPerSecond = $dsn->getOption('max_per_second');
        if (null !== $maxPerSecond) {
            $deadlineBoundTransport->setMaxPerSecond((float) $maxPerSecond);
        }

        $restartThreshold = $dsn->getOption('restart_threshold');
        if (null !== $restartThreshold) {
            $deadlineBoundTransport->setRestartThreshold((int) $restartThreshold, (int) $dsn->getOption('restart_threshold_sleep', 0));
        }

        $pingThreshold = $dsn->getOption('ping_threshold');
        if (null !== $pingThreshold) {
            $deadlineBoundTransport->setPingThreshold((int) $pingThreshold);
        }

        return $deadlineBoundTransport;
    }
}
