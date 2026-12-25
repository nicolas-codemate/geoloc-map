<?php

declare(strict_types=1);

namespace App\Form;

use App\Enum\EncryptionKeySetupRequirement;
use App\Model\AdministrationSetupRequirements;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Holds only the fields the requirements ask. A generated key is never a field: the page shows the key kept in the session,
 * and the submission saves that key.
 */
final class AdministrationSetupType extends AbstractType
{
    public const string ENCRYPTION_KEY_COPIED_FIELD = 'encryptionKeyCopied';

    public const string EXISTING_ENCRYPTION_KEY_FIELD = 'existingEncryptionKey';

    public const string PASSWORD_FIELD = 'password';

    public const int MINIMUM_PASSWORD_LENGTH = 12;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $requirements = $options['requirements'];
        assert($requirements instanceof AdministrationSetupRequirements);

        match ($requirements->encryptionKeyRequirement) {
            EncryptionKeySetupRequirement::GenerateNew => $builder->add(self::ENCRYPTION_KEY_COPIED_FIELD, CheckboxType::class, [
                'label' => "J'ai copié la clé en lieu sûr",
                'constraints' => [
                    new IsTrue(message: 'Cochez la case une fois la clé copiée en lieu sûr.'),
                ],
            ]),
            EncryptionKeySetupRequirement::AskExisting => $builder->add(self::EXISTING_ENCRYPTION_KEY_FIELD, TextType::class, [
                'label' => 'Clé de chiffrement',
                'help' => '43 caractères, tels que la clé a été copiée lors de la première installation.',
                'attr' => ['autocomplete' => 'off', 'spellcheck' => 'false', 'autocapitalize' => 'off'],
                'constraints' => [
                    new NotBlank(message: 'Saisissez la clé de chiffrement.'),
                ],
            ]),
            EncryptionKeySetupRequirement::NotNeeded,
            EncryptionKeySetupRequirement::UnusableKeyFile => $builder,
        };

        if ($requirements->asksPassword) {
            $builder->add(self::PASSWORD_FIELD, RepeatedType::class, [
                'type' => PasswordType::class,
                'invalid_message' => 'Les deux mots de passe ne correspondent pas.',
                'error_mapping' => ['.' => 'first'],
                'first_options' => [
                    'label' => "Mot de passe de l'administration",
                    'help' => sprintf('%d caractères au minimum. Une phrase de plusieurs mots est plus facile à retenir.', self::MINIMUM_PASSWORD_LENGTH),
                    'attr' => ['autocomplete' => 'new-password', 'minlength' => self::MINIMUM_PASSWORD_LENGTH],
                ],
                'second_options' => [
                    'label' => 'Confirmez le mot de passe',
                    'attr' => ['autocomplete' => 'new-password'],
                ],
                'constraints' => [
                    new NotBlank(message: 'Saisissez un mot de passe.'),
                    new Length(min: self::MINIMUM_PASSWORD_LENGTH, minMessage: 'Le mot de passe doit compter au moins {{ limit }} caractères.'),
                    new Length(max: PasswordHasherInterface::MAX_PASSWORD_LENGTH, countUnit: Length::COUNT_BYTES, maxMessage: 'Le mot de passe est trop long.'),
                ],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('requirements');
        $resolver->setAllowedTypes('requirements', AdministrationSetupRequirements::class);
    }
}
