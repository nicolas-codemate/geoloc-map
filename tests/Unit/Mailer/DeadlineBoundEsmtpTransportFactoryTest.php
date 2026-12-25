<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mailer;

use App\Mailer\DeadlineBoundEsmtpTransportFactory;
use App\Mailer\DeadlineBoundSocketStream;
use App\Mailer\SmtpSendDeadline;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;

class DeadlineBoundEsmtpTransportFactoryTest extends TestCase
{
    public function testTheThrottlingAndRestartSettingsOfTheDsnAreKept(): void
    {
        $dsn = Dsn::fromString('smtp://127.0.0.1:2525?max_per_second=2.5&restart_threshold=10&restart_threshold_sleep=3&ping_threshold=42');

        $createdTransport = $this->createFactory(new EsmtpTransportFactory())->create($dsn);

        $this->assertInstanceOf(EsmtpTransport::class, $createdTransport);
        $this->assertInstanceOf(DeadlineBoundSocketStream::class, $createdTransport->getStream());
        $this->assertSame(2.5, $this->readPrivateProperty($createdTransport, AbstractTransport::class, 'rate'));
        $this->assertSame(10, $this->readPrivateProperty($createdTransport, SmtpTransport::class, 'restartThreshold'));
        $this->assertSame(3, $this->readPrivateProperty($createdTransport, SmtpTransport::class, 'restartThresholdSleep'));
        $this->assertSame(42, $this->readPrivateProperty($createdTransport, SmtpTransport::class, 'pingThreshold'));
    }

    public function testAVendorFactoryThatNoLongerBuildsAnEsmtpTransportIsRefused(): void
    {
        $factory = $this->createFactory($this->createVendorFactoryReturning(new NullTransport()));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no longer builds an EsmtpTransport');

        $factory->create(Dsn::fromString('smtp://127.0.0.1:25'));
    }

    public function testAVendorTransportThatNoLongerUsesASocketStreamIsRefused(): void
    {
        $transportOnAnotherStream = new EsmtpTransport(stream: new DeadlineBoundSocketStream(new SocketStream(), new SmtpSendDeadline()));
        $factory = $this->createFactory($this->createVendorFactoryReturning($transportOnAnotherStream));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no longer uses a SocketStream');

        $factory->create(Dsn::fromString('smtp://127.0.0.1:25'));
    }

    private function createFactory(TransportFactoryInterface $vendorSmtpTransportFactory): DeadlineBoundEsmtpTransportFactory
    {
        return new DeadlineBoundEsmtpTransportFactory($vendorSmtpTransportFactory, new EventDispatcher(), new NullLogger(), new SmtpSendDeadline());
    }

    private function createVendorFactoryReturning(TransportInterface $builtTransport): TransportFactoryInterface
    {
        $vendorSmtpTransportFactory = $this->createStub(TransportFactoryInterface::class);
        $vendorSmtpTransportFactory->method('create')->willReturn($builtTransport);

        return $vendorSmtpTransportFactory;
    }

    /**
     * @param class-string $declaringClass
     */
    private function readPrivateProperty(object $transport, string $declaringClass, string $propertyName): mixed
    {
        return new ReflectionProperty($declaringClass, $propertyName)->getValue($transport);
    }
}
