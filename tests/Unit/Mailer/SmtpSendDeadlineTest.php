<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mailer;

use App\Mailer\SmtpSendDeadline;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SmtpSendDeadlineTest extends TestCase
{
    public function testThereIsNoTimeLeftToReadOutsideASend(): void
    {
        $this->assertNull((new SmtpSendDeadline())->findSecondsLeft());
    }

    public function testTheTimeLeftIsPositiveAndBelowTheAllowedSecondsInsideASend(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();

        $secondsLeft = $smtpSendDeadline->runWithin(8.0, static fn (): ?float => $smtpSendDeadline->findSecondsLeft());

        $this->assertNotNull($secondsLeft);
        $this->assertGreaterThan(7.9, $secondsLeft);
        $this->assertLessThanOrEqual(8.0, $secondsLeft);
    }

    public function testRunWithinReturnsTheResultOfTheSend(): void
    {
        $this->assertSame('sent', (new SmtpSendDeadline())->runWithin(1.0, static fn (): string => 'sent'));
    }

    public function testTheDeadlineIsClearedAfterASuccessfulSend(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();

        $smtpSendDeadline->runWithin(1.0, static fn (): null => null);

        $this->assertNull($smtpSendDeadline->findSecondsLeft());
    }

    public function testTheDeadlineIsClearedAfterAFailedSend(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();

        try {
            $smtpSendDeadline->runWithin(1.0, static function (): never {
                throw new RuntimeException('send failed');
            });
            $this->fail('The failure of the send must reach the caller.');
        } catch (RuntimeException) {
            $this->assertNull($smtpSendDeadline->findSecondsLeft());
        }
    }

    public function testTheTimeLeftBecomesNegativeOnceTheDeadlinePassed(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();

        $secondsLeft = $smtpSendDeadline->runWithin(0.0, static function () use ($smtpSendDeadline): ?float {
            usleep(1000);

            return $smtpSendDeadline->findSecondsLeft();
        });

        $this->assertNotNull($secondsLeft);
        $this->assertLessThan(0.0, $secondsLeft);
    }

    public function testANestedSendRestoresTheDeadlineOfTheOuterSend(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();

        $secondsLeftAfterTheNestedSend = $smtpSendDeadline->runWithin(8.0, static function () use ($smtpSendDeadline): ?float {
            $smtpSendDeadline->runWithin(1.0, static fn (): null => null);

            return $smtpSendDeadline->findSecondsLeft();
        });

        $this->assertNotNull($secondsLeftAfterTheNestedSend);
        $this->assertGreaterThan(7.0, $secondsLeftAfterTheNestedSend);
    }
}
