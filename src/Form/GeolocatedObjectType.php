<?php

declare(strict_types=1);

namespace App\Form;

use App\Enum\GeolocationSourceType;
use App\Form\Model\GeolocatedObjectSettings;
use App\Form\Model\QueryParameterSettings;
use App\Validator\CoordinateJsonPathRequirements;
use App\Validator\GeolocatedObjectNameRequirements;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class GeolocatedObjectType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $geolocatedObjectSettings = $options['data'];
        $storedSecretQueryParameterKeys = $geolocatedObjectSettings instanceof GeolocatedObjectSettings
            ? $geolocatedObjectSettings->storedSecretQueryParameterKeys
            : [];

        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom',
                'help' => "Il identifie le marqueur et s'affiche dans son infobulle.",
                'attr' => ['maxlength' => GeolocatedObjectNameRequirements::MAXIMUM_LENGTH],
            ])
            ->add('sourceType', EnumType::class, [
                'class' => GeolocationSourceType::class,
                'label' => 'Type de source',
                'help' => 'La simulation génère des positions fictives autour du centre de la carte.',
                'expanded' => true,
                'choice_label' => static fn (GeolocationSourceType $sourceType): string => $sourceType->getFrenchLabel(),
            ])
            ->add('url', TextType::class, [
                'label' => 'URL',
                'required' => false,
                'help' => "Adresse absolue en http ou https, par exemple https://api.example.com/position. Elle s'affiche en clair : placez les clés d'API et les jetons dans les paramètres de requête, enregistrés chiffrés.",
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('queryParameters', CollectionType::class, [
                'label' => 'Paramètres de requête',
                'help' => "La valeur d'un paramètre dont la clé contient key, token, secret, password ou auth n'est jamais réaffichée.",
                'entry_type' => QueryParameterType::class,
                'entry_options' => [
                    'label' => false,
                    'stored_secret_query_parameter_keys' => $storedSecretQueryParameterKeys,
                ],
                'allow_add' => true,
                'allow_delete' => true,
                'error_bubbling' => false,
                'prototype_name' => '__parameter__',
                'error_summary_entry_name' => 'Paramètre',
                'prototype_data' => new QueryParameterSettings(),
            ])
            ->add('latitudeJsonPath', TextType::class, [
                'label' => 'Chemin de la latitude',
                'required' => false,
                'help' => 'Une clé de premier niveau : lat pour la réponse {"lat": 48.85, "lng": 2.35}. Ou un chemin imbriqué : position.lat pour la réponse {"position": {"lat": 48.85}}.',
                'attr' => ['maxlength' => CoordinateJsonPathRequirements::MAXIMUM_LENGTH],
            ])
            ->add('longitudeJsonPath', TextType::class, [
                'label' => 'Chemin de la longitude',
                'required' => false,
                'help' => 'Une clé de premier niveau : lng pour la réponse {"lat": 48.85, "lng": 2.35}. Ou un chemin imbriqué : position.lng pour la réponse {"position": {"lng": 2.35}}.',
                'attr' => ['maxlength' => CoordinateJsonPathRequirements::MAXIMUM_LENGTH],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => GeolocatedObjectSettings::class,
        ]);
    }
}
