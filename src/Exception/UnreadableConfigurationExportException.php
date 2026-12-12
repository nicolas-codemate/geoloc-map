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
        $unreadableObjectCount = count($unreadableObjectLabels);
        $unreadableObjectSentence = 1 === $unreadableObjectCount
            ? '1 objet ne peut pas être déchiffré'
            : sprintf('%d objets ne peuvent pas être déchiffrés', $unreadableObjectCount);

        parent::__construct(sprintf("L'export est impossible : %s. Vérifiez GEOLOC_ENCRYPTION_KEY.", $unreadableObjectSentence));
    }
}
