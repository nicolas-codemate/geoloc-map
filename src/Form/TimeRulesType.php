<?php

declare(strict_types=1);

namespace App\Form;

use App\Form\Model\TimeRuleSettings;
use App\Form\Model\TimeRulesSettings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class TimeRulesType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('timeRules', CollectionType::class, [
            'label' => false,
            'entry_type' => TimeRuleType::class,
            'entry_options' => ['label' => false],
            'allow_add' => true,
            'allow_delete' => true,
            'error_bubbling' => false,
            'prototype_name' => '__rule__',
            'error_summary_entry_name' => 'Règle de priorité',
            'prototype_data' => new TimeRuleSettings(),
        ]);

        $builder->add('timeRulesVersion', HiddenType::class);
        $builder->get('timeRulesVersion')->addModelTransformer(new CallbackTransformer(
            static fn (?int $timeRulesVersion): string => null === $timeRulesVersion ? '' : (string) $timeRulesVersion,
            static fn (?string $submittedTimeRulesVersion): ?int => null !== $submittedTimeRulesVersion && ctype_digit($submittedTimeRulesVersion) ? (int) $submittedTimeRulesVersion : null,
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => TimeRulesSettings::class,
            'csrf_message' => ExpiredFormMessage::TEXT,
        ]);
    }
}
