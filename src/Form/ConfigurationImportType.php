<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\MapConfigurationImporter;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;

final class ConfigurationImportType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('configurationFile', FileType::class, [
            'label' => 'Fichier de configuration (JSON)',
            'help' => '1 Mo au maximum.',
            'attr' => ['accept' => '.json,application/json'],
            'constraints' => [
                new NotNull(message: 'Choisissez un fichier JSON.'),
                new File(
                    maxSize: MapConfigurationImporter::MAXIMUM_FILE_SIZE_IN_BYTES,
                    maxSizeMessage: MapConfigurationImporter::FILE_TOO_LARGE_MESSAGE,
                    uploadIniSizeErrorMessage: MapConfigurationImporter::FILE_TOO_LARGE_MESSAGE,
                ),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_message' => 'Le formulaire a expiré. Rechargez la page et recommencez.',
            'upload_max_size_message' => static fn(): string => MapConfigurationImporter::FILE_TOO_LARGE_MESSAGE,
        ]);
    }
}
