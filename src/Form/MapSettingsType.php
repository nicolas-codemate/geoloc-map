<?php

declare(strict_types=1);

namespace App\Form;

use App\Form\Model\MapSettings;
use App\Model\Coordinates;
use App\Model\MapConfig;
use App\Validator\CustomMessageRequirements;
use App\Validator\DefaultZoomLevelRequirements;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\MapNameRequirements;
use App\Validator\RefreshIntervalRequirements;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class MapSettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom de la carte',
                'help' => "Lettres, chiffres, « _ » et « - ». Le nom fait partie de l'adresse publique.",
                'attr' => ['maxlength' => MapNameRequirements::MAXIMUM_LENGTH],
            ])
            ->add('defaultLatitude', NumberType::class, [
                'label' => 'Latitude du centre par défaut',
                'help' => 'Collez « 48.8566, 2.3522 » pour remplir aussi la longitude.',
                'html5' => true,
                'scale' => Coordinates::DEFAULT_COORDINATE_DECIMALS,
                'invalid_message' => 'La latitude doit être un nombre.',
                'attr' => ['step' => 'any', 'min' => Coordinates::MINIMUM_LATITUDE, 'max' => Coordinates::MAXIMUM_LATITUDE],
            ])
            ->add('defaultLongitude', NumberType::class, [
                'label' => 'Longitude du centre par défaut',
                'html5' => true,
                'scale' => Coordinates::DEFAULT_COORDINATE_DECIMALS,
                'invalid_message' => 'La longitude doit être un nombre.',
                'attr' => ['step' => 'any', 'min' => Coordinates::MINIMUM_LONGITUDE, 'max' => Coordinates::MAXIMUM_LONGITUDE],
            ])
            ->add('defaultZoomLevel', IntegerType::class, [
                'label' => 'Niveau de zoom par défaut',
                'help' => sprintf('De %d (monde entier) à %d (rue).', DefaultZoomLevelRequirements::MINIMUM, DefaultZoomLevelRequirements::MAXIMUM),
                'invalid_message' => 'Le niveau de zoom doit être un nombre entier.',
                'attr' => ['min' => DefaultZoomLevelRequirements::MINIMUM, 'max' => DefaultZoomLevelRequirements::MAXIMUM],
            ])
            ->add('refreshIntervalInSeconds', IntegerType::class, [
                'label' => 'Intervalle de rafraîchissement',
                'invalid_message' => "L'intervalle de rafraîchissement doit être un nombre entier de secondes.",
                'attr' => ['min' => intdiv(RefreshIntervalRequirements::MINIMUM_IN_MILLISECONDS, RefreshIntervalRequirements::MILLISECONDS_PER_SECOND)],
            ])
            ->add('lastKnownPositionMaxAgeInMinutes', IntegerType::class, [
                'label' => 'Afficher la dernière position connue pendant',
                'help' => 'Au-delà de cette durée sans position, la carte affiche le message hors service.',
                'invalid_message' => "La durée d'affichage de la dernière position connue doit être un nombre entier de minutes.",
                'attr' => ['min' => intdiv(LastKnownPositionMaxAgeRequirements::MINIMUM_IN_SECONDS, LastKnownPositionMaxAgeRequirements::SECONDS_PER_MINUTE)],
            ])
            ->add('customMessage', TextareaType::class, [
                'label' => 'Message personnalisé (facultatif)',
                'required' => false,
                'help' => sprintf(
                    '<p>Ce message apparaît sur la page publique dans deux cas :</p><ul class="help-list"><li>La carte est ouverte, mais aucun objet n\'a de position : il remplace « %s ».</li><li>La carte est fermée : il s\'affiche sous « Carte fermée, réouverture lundi à 8h ».</li></ul>',
                    htmlspecialchars(MapConfig::DEFAULT_CUSTOM_MESSAGE),
                ),
                'help_html' => true,
                'attr' => ['maxlength' => CustomMessageRequirements::MAXIMUM_LENGTH, 'rows' => 3],
            ]);

        if ($options['is_edit']) {
            $builder->add('displayedMapId', HiddenIntegerType::class);
            $builder->add('renameConfirmed', CheckboxType::class, [
                'label' => "Je confirme le renommage : l'ancienne adresse ne répondra plus",
                'required' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => MapSettings::class,
            'is_edit' => false,
            'error_mapping' => [
                'refreshInterval' => 'refreshIntervalInSeconds',
                'lastKnownPositionMaxAge' => 'lastKnownPositionMaxAgeInMinutes',
            ],
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
