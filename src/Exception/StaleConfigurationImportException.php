<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

class StaleConfigurationImportException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct("La configuration a été modifiée depuis l'aperçu : aucune carte n'a été remplacée. Relancez l'import pour voir un aperçu à jour.");
    }
}
