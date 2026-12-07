<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

class StaleConfigurationImportException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The stored configuration changed since its fingerprint was taken: nothing was replaced.');
    }
}
