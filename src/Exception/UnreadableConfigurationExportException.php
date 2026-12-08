<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

class UnreadableConfigurationExportException extends RuntimeException
{
    /**
     * @param list<string> $unreadableObjectLabels e.g. carte « my_car », objet « Van »
     */
    public function __construct(public readonly array $unreadableObjectLabels)
    {
        parent::__construct(sprintf(
            "L'export est impossible : %d objet(s) ne peuvent pas être déchiffrés. Vérifiez GEOLOC_ENCRYPTION_KEY.",
            count($unreadableObjectLabels),
        ));
    }
}
