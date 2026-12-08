<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\Mailer\Exception\TransportException;

class SmtpSendDeadlineReachedException extends TransportException
{
    public function __construct()
    {
        parent::__construct('The SMTP send did not end within its time limit.');
    }
}
