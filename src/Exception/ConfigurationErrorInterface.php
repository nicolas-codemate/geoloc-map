<?php

declare(strict_types=1);

namespace App\Exception;

use Throwable;

/**
 * A setting of the installation is refused. The message is shown to the operator as it is: it tells how to fix the setting and holds no secret.
 */
interface ConfigurationErrorInterface extends Throwable
{
}
