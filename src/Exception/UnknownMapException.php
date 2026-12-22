<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * No stored map has the name given in an administration address. Its message never carries that name, which comes from the browser.
 */
class UnknownMapException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No stored map has the requested name.');
    }
}
