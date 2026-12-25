<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\AdministratorLoginLogListener;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

class AdministratorLoginLogListenerTest extends TestCase
{
    private const string CLIENT_ADDRESS = '203.0.113.7';
    private const string SUBMITTED_PASSWORD = 'submitted administrator password';

    private BufferingLogger $logger;
    private AdministratorLoginLogListener $administratorLoginLogListener;

    protected function setUp(): void
    {
        $this->logger = new BufferingLogger();
        $this->administratorLoginLogListener = new AdministratorLoginLogListener($this->logger);
    }

    public function testLoginSuccessIsLoggedAtInfoWithTheClientAddress(): void
    {
        $this->administratorLoginLogListener->onLoginSuccess($this->createLoginSuccessEvent());

        $this->assertSame(
            [[LogLevel::INFO, 'Administrator logged in.', ['client_ip' => self::CLIENT_ADDRESS]]],
            $this->logger->cleanLogs(),
        );
    }

    public function testRefusedPasswordIsLoggedAtWarningWithTheClientAddressAndTheReason(): void
    {
        $this->administratorLoginLogListener->onLoginFailure($this->createLoginFailureEvent(new BadCredentialsException()));

        $this->assertSame(
            [[LogLevel::WARNING, 'Administrator login refused.', ['client_ip' => self::CLIENT_ADDRESS, 'reason' => 'Invalid credentials.']]],
            $this->logger->cleanLogs(),
        );
    }

    public function testThrottledLoginIsLoggedWithTheThrottlingReason(): void
    {
        $this->administratorLoginLogListener->onLoginFailure($this->createLoginFailureEvent(new TooManyLoginAttemptsAuthenticationException(15)));

        $this->assertSame(
            [[LogLevel::WARNING, 'Administrator login refused.', ['client_ip' => self::CLIENT_ADDRESS, 'reason' => 'Too many failed login attempts, please try again in %minutes% minutes.']]],
            $this->logger->cleanLogs(),
        );
    }

    public function testSubmittedPasswordIsNeverLogged(): void
    {
        $this->administratorLoginLogListener->onLoginSuccess($this->createLoginSuccessEvent());
        $this->administratorLoginLogListener->onLoginFailure($this->createLoginFailureEvent(new BadCredentialsException()));

        $loggedRecords = $this->logger->cleanLogs();
        $this->assertCount(2, $loggedRecords);
        $this->assertStringNotContainsString(self::SUBMITTED_PASSWORD, serialize($loggedRecords));
    }

    private function createLoginSuccessEvent(): LoginSuccessEvent
    {
        return new LoginSuccessEvent(
            $this->createStub(AuthenticatorInterface::class),
            $this->createSubmittedPassport(),
            $this->createStub(TokenInterface::class),
            $this->createLoginRequest(),
            null,
            'admin',
        );
    }

    private function createLoginFailureEvent(AuthenticationException $authenticationException): LoginFailureEvent
    {
        return new LoginFailureEvent(
            $authenticationException,
            $this->createStub(AuthenticatorInterface::class),
            $this->createLoginRequest(),
            null,
            'admin',
            $this->createSubmittedPassport(),
        );
    }

    private function createSubmittedPassport(): Passport
    {
        return new Passport(new UserBadge('admin'), new PasswordCredentials(self::SUBMITTED_PASSWORD));
    }

    private function createLoginRequest(): Request
    {
        return Request::create(
            '/admin/login',
            'POST',
            ['_username' => 'admin', '_password' => self::SUBMITTED_PASSWORD],
            server: ['REMOTE_ADDR' => self::CLIENT_ADDRESS],
        );
    }
}
