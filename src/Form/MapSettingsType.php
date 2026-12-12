<?php

declare(strict_types=1);

namespace App\Form;

use App\Form\Model\MapSettings;
use App\Model\Coordinates;
use App\Model\MapConfig;
use App\Validator\LastKnownPositionMaxAgeRequirements;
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
                'attr' => ['maxlength' => 255],
            ])
            ->add('defaultLatitude', NumberType::class, [
                'label' => 'Latitude du centre par défaut',
                'help' => 'Collez « 48.8566, 2.3522 » pour remplir aussi la longitude.',
                'html5' => true,
                'scale' => Coordinates::DEFAULT_COORDINATE_DECIMALS,
                'invalid_message' => 'La latitude doit être un nombre.',
                'attr' => ['step' => 'any', 'min' => -90, 'max' => 90],
            ])
            ->add('defaultLongitude', NumberType::class, [
                'label' => 'Longitude du centre par défaut',
                'html5' => true,
                'scale' => Coordinates::DEFAULT_COORDINATE_DECIMALS,
                'invalid_message' => 'La longitude doit être un nombre.',
                'attr' => ['step' => 'any', 'min' => -180, 'max' => 180],
            ])
            ->add('defaultZoomLevel', IntegerType::class, [
                'label' => 'Niveau de zoom par défaut',
                'help' => 'De 0 (monde entier) à 19 (rue).',
                'invalid_message' => 'Le niveau de zoom doit être un nombre entier.',
                'attr' => ['min' => 0, 'max' => 19],
            ])
            ->add('refreshIntervalInSeconds', IntegerType::class, [
                'label' => 'Intervalle de rafraîchissement',
                'invalid_message' => "L'intervalle de rafraîchissement doit être un nombre entier de secondes.",
                'attr' => ['min' => 1],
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
                'attr' => ['maxlength' => 500, 'rows' => 3],
            ]);

        if ($options['is_edit']) {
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
            'csrf_message' => ExpiredFormMessage::TEXT,
            'error_mapping' => [
                'refreshInterval' => 'refreshIntervalInSeconds',
                'lastKnownPositionMaxAge' => 'lastKnownPositionMaxAgeInMinutes',
            ],
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
