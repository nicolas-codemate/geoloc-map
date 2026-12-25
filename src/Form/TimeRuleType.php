<?php

declare(strict_types=1);

namespace App\Form;

use App\Enum\FrenchHoliday;
use App\Enum\TimeRuleMode;
use App\Enum\Weekday;
use App\Form\DataTransformer\DayListTransformer;
use App\Form\Model\TimeRuleSettings;
use App\Form\Model\TimeSlotSettings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class TimeRuleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('mode', EnumType::class, [
                'class' => TimeRuleMode::class,
                'label' => 'Mode',
                'expanded' => true,
                'choice_label' => static fn (TimeRuleMode $mode): string => $mode->getFrenchLabel(),
            ])
            ->add('weekdays', EnumType::class, [
                'class' => Weekday::class,
                'label' => 'Jours de la semaine',
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'choice_label' => static fn (Weekday $weekday): string => $weekday->getFrenchLabel(),
            ])
            ->add('allFrenchHolidays', CheckboxType::class, [
                'label' => 'Tous les jours fériés',
                'required' => false,
            ])
            ->add('holidays', EnumType::class, [
                'class' => FrenchHoliday::class,
                'label' => 'Jours fériés précis',
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'choice_label' => static fn (FrenchHoliday $holiday): string => $holiday->getFrenchLabel(),
            ])
            ->add('dates', TextType::class, [
                'label' => 'Dates',
                'required' => false,
                'help' => 'Sans année, la date revient chaque année.',
                'invalid_message' => 'Saisissez des dates comme 24/12 ou 24/12/2025, séparées par des virgules.',
            ])
            ->add('timeSlots', CollectionType::class, [
                'label' => 'Créneaux horaires',
                'help' => 'Saisissez une heure comme 8h, 8h30 ou 08:30. Début et fin inclus. Un créneau ne peut pas passer minuit : pour ouvrir de 22h à 6h, saisissez deux créneaux, de 22h à 23h59 et de 0h à 6h.',
                'entry_type' => TimeSlotType::class,
                'entry_options' => ['label' => false],
                'allow_add' => true,
                'allow_delete' => true,
                'error_bubbling' => false,
                'prototype_name' => '__slot__',
                'error_summary_entry_name' => 'Créneau',
                'prototype_data' => new TimeSlotSettings(),
            ]);

        $builder->get('dates')->addViewTransformer(new DayListTransformer());
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => TimeRuleSettings::class,
            'error_bubbling' => false,
            'error_mapping' => ['pivotTimeSlots' => 'timeSlots'],
        ]);
    }
}
