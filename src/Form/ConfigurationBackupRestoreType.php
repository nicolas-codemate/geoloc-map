<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;

final class ConfigurationBackupRestoreType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('backupFile', FileType::class, [
            'label' => 'Fichier de sauvegarde (.json ou .json.enc)',
            'help' => "Fichier obtenu avec « Télécharger », ou copié depuis le dossier des sauvegardes d'une instance qui utilise la même clé de chiffrement. 1 Mo au maximum.",
            'attr' => ['accept' => '.json,.enc,application/json,application/octet-stream'],
            'constraints' => [
                new NotNull(message: 'Choisissez un fichier de sauvegarde.'),
                new File(
                    maxSize: ConfigurationImportType::MAXIMUM_FILE_SIZE_IN_BYTES,
                    maxSizeMessage: ConfigurationImportType::FILE_TOO_LARGE_MESSAGE,
                    uploadIniSizeErrorMessage: ConfigurationImportType::FILE_TOO_LARGE_MESSAGE,
                    disallowEmptyMessage: 'Le fichier est vide.',
                ),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_message' => ExpiredFormMessage::TEXT,
            'upload_max_size_message' => static fn(): string => ConfigurationImportType::FILE_TOO_LARGE_MESSAGE,
        ]);
    }
}
