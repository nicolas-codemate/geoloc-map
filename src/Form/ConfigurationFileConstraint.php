<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Validator\Constraints\File;

final class ConfigurationFileConstraint
{
    private const string UPLOAD_FAILED_ON_THE_SERVER_MESSAGE = "Le serveur n'a pas pu recevoir le fichier. Réessayez, puis signalez-le à la personne qui a installé l'application.";

    public static function build(string $emptyFileMessage): File
    {
        return new File(
            maxSize: ConfigurationImportType::MAXIMUM_FILE_SIZE_IN_BYTES,
            notFoundMessage: 'Le fichier est introuvable. Choisissez-le de nouveau.',
            notReadableMessage: 'Le fichier ne peut pas être lu. Choisissez-le de nouveau.',
            maxSizeMessage: ConfigurationImportType::FILE_TOO_LARGE_MESSAGE,
            disallowEmptyMessage: $emptyFileMessage,
            uploadIniSizeErrorMessage: ConfigurationImportType::FILE_TOO_LARGE_MESSAGE,
            uploadFormSizeErrorMessage: ConfigurationImportType::FILE_TOO_LARGE_MESSAGE,
            uploadPartialErrorMessage: "Le fichier n'a été reçu qu'en partie. Envoyez-le de nouveau.",
            uploadNoFileErrorMessage: 'Aucun fichier reçu. Choisissez un fichier.',
            uploadNoTmpDirErrorMessage: self::UPLOAD_FAILED_ON_THE_SERVER_MESSAGE,
            uploadCantWriteErrorMessage: self::UPLOAD_FAILED_ON_THE_SERVER_MESSAGE,
            uploadExtensionErrorMessage: self::UPLOAD_FAILED_ON_THE_SERVER_MESSAGE,
            uploadErrorMessage: self::UPLOAD_FAILED_ON_THE_SERVER_MESSAGE,
        );
    }
}
