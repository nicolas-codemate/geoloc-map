<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\NotNull;

final class ConfigurationBackupRestoreType extends AbstractType
{
    public const string ALLOW_RESTORE_WITHOUT_PRIOR_BACKUP_LABEL = 'Restaurer même si la configuration actuelle ne peut pas être sauvegardée';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('backupFile', FileType::class, [
                'label' => 'Sauvegarde chiffrée (.json.enc)',
                'help' => '1 Mo au maximum.',
                'attr' => ['accept' => '.enc,application/octet-stream'],
                'constraints' => [
                    new NotNull(message: 'Choisissez un fichier de sauvegarde.'),
                    new File(
                        maxSize: ConfigurationImportType::MAXIMUM_FILE_SIZE_IN_BYTES,
                        maxSizeMessage: ConfigurationImportType::FILE_TOO_LARGE_MESSAGE,
                        uploadIniSizeErrorMessage: ConfigurationImportType::FILE_TOO_LARGE_MESSAGE,
                        disallowEmptyMessage: 'Le fichier est vide.',
                    ),
                ],
            ])
            ->add('confirmReplacement', CheckboxType::class, [
                'label' => 'Je confirme le remplacement de toute la configuration actuelle.',
                'constraints' => [
                    new IsTrue(message: 'Cochez la confirmation pour restaurer.'),
                ],
            ])
            ->add('allowRestoreWithoutPriorBackup', CheckboxType::class, [
                'label' => self::ALLOW_RESTORE_WITHOUT_PRIOR_BACKUP_LABEL,
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_message' => 'Le formulaire a expiré. Rechargez la page et recommencez.',
            'upload_max_size_message' => static fn(): string => ConfigurationImportType::FILE_TOO_LARGE_MESSAGE,
        ]);
    }
}
