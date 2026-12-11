<?php

declare(strict_types=1);

namespace App\Form;

use App\Enum\FrenchDateFormat;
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
                'choice_label' => static fn (FrenchHoliday $holiday): string => $holiday->getFrenchName(),
            ])
            ->add('annualDates', TextType::class, [
                'label' => 'Dates annuelles',
                'required' => false,
                'help' => 'Format JJ/MM, séparées par des virgules, par exemple 01/05, 24/12. Le 29 février (29/02) est accepté.',
                'invalid_message' => 'Saisissez des dates annuelles au format JJ/MM, séparées par des virgules.',
            ])
            ->add('fullDates', TextType::class, [
                'label' => 'Dates précises',
                'required' => false,
                'help' => 'Format JJ/MM/AAAA, séparées par des virgules, par exemple 24/12/2025.',
                'invalid_message' => 'Saisissez des dates au format JJ/MM/AAAA, séparées par des virgules.',
            ])
            ->add('mode', EnumType::class, [
                'class' => TimeRuleMode::class,
                'label' => 'Mode',
                'expanded' => true,
                'choice_label' => static fn (TimeRuleMode $mode): string => $mode->getFrenchLabel(),
            ])
            ->add('timeSlots', CollectionType::class, [
                'label' => 'Créneaux horaires',
                'help' => "Saisissez une heure comme 8h, 8h30 ou 08:30, elle est enregistrée au format HH:MM. Début et fin inclus. Un créneau ne peut pas passer minuit : pour ouvrir de 22:00 à 06:00, saisissez deux créneaux, de 22:00 à 23:59 et de 00:00 à 06:00.",
                'entry_type' => TimeSlotType::class,
                'entry_options' => ['label' => false],
                'allow_add' => true,
                'allow_delete' => true,
                'error_bubbling' => false,
                'prototype_name' => '__slot__',
                'error_summary_entry_name' => 'Créneau',
                'prototype_data' => new TimeSlotSettings(),
            ]);

        $builder->get('annualDates')->addViewTransformer(new DayListTransformer(FrenchDateFormat::DayAndMonth));
        $builder->get('fullDates')->addViewTransformer(new DayListTransformer(FrenchDateFormat::DayMonthAndYear));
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
