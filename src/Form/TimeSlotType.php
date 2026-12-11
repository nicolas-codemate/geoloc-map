<?php

declare(strict_types=1);

namespace App\Form;

use App\Form\DataTransformer\FrenchTimeTransformer;
use App\Form\Model\TimeSlotSettings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class TimeSlotType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('startTime', TextType::class, [
                'label' => 'Début',
                'required' => false,
                'attr' => ['maxlength' => 5, 'placeholder' => 'HH:MM'],
            ])
            ->add('endTime', TextType::class, [
                'label' => 'Fin',
                'required' => false,
                'attr' => ['maxlength' => 5, 'placeholder' => 'HH:MM'],
            ]);

        $builder->get('startTime')->addViewTransformer(new FrenchTimeTransformer());
        $builder->get('endTime')->addViewTransformer(new FrenchTimeTransformer());
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => TimeSlotSettings::class]);
    }
}
