<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;

final class ConfigurationImportType extends AbstractType
{
    public const int MAXIMUM_FILE_SIZE_IN_BYTES = 1_048_576;

    private const string FILE_TOO_LARGE_MESSAGE = 'Le fichier dépasse la taille maximale de 1 Mo.';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('configurationFile', FileType::class, [
            'label' => 'Fichier de configuration (JSON)',
            'help' => '1 Mo au maximum.',
            'attr' => ['accept' => '.json,application/json'],
            'constraints' => [
                new NotNull(message: 'Choisissez un fichier JSON.'),
                new File(
                    maxSize: self::MAXIMUM_FILE_SIZE_IN_BYTES,
                    maxSizeMessage: self::FILE_TOO_LARGE_MESSAGE,
                    uploadIniSizeErrorMessage: self::FILE_TOO_LARGE_MESSAGE,
                ),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_message' => 'Le formulaire a expiré. Rechargez la page et recommencez.',
            'upload_max_size_message' => static fn(): string => self::FILE_TOO_LARGE_MESSAGE,
        ]);
    }
}
