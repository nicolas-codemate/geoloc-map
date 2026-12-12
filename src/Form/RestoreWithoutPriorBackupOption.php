<?php

declare(strict_types=1);

namespace App\Form;

final class RestoreWithoutPriorBackupOption
{
    public const string LABEL = 'Restaurer sans sauvegarder la configuration actuelle';

    public const string CONSEQUENCE = 'La configuration actuelle sera perdue définitivement.';
}
