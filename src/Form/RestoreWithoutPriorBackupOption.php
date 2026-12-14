<?php

declare(strict_types=1);

namespace App\Form;

final class RestoreWithoutPriorBackupOption
{
    public const string LABEL = 'Restaurer sans sauvegarder la configuration actuelle';

    public const string CONSEQUENCE = 'La configuration actuelle sera perdue définitivement.';

    public const string UNREADABLE_CURRENT_CONFIGURATION_FORMAT = "La configuration actuelle ne peut pas être sauvegardée d'abord, car des objets ne peuvent pas être déchiffrés (%s).";

    public const string UNREADABLE_OBJECT_LABEL_SEPARATOR = "\u{202F}; ";
}
