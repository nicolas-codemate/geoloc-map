<?php

declare(strict_types=1);

namespace App\Form;

use App\Form\Model\QueryParameterSettings;
use App\Security\SecretQueryParameterKey;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class QueryParameterType extends AbstractType
{
    private const string STORED_SECRET_VALUE_PLACEHOLDER = 'valeur enregistrée';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('key', TextType::class, [
                'label' => 'Clé',
                'required' => false,
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('value', TextType::class, [
                'label' => 'Valeur',
                'required' => false,
                'trim' => false,
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('storedKey', HiddenType::class, ['trim' => false]);
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $submittedKey = (string) $view['key']->vars['value'];
        $storedKey = (string) $view['storedKey']->vars['value'];
        $storedSecretQueryParameterKeys = $options['stored_secret_query_parameter_keys'];

        $hasStoredSecretValue = '' !== $storedKey && in_array($storedKey, $storedSecretQueryParameterKeys, true);
        $view->vars['has_stored_secret_value'] = $hasStoredSecretValue;
        $view->vars['typed_secret_value_was_discarded'] = false;

        $isSecretRow = SecretQueryParameterKey::matches($submittedKey) || SecretQueryParameterKey::matches($storedKey) || $hasStoredSecretValue;
        if (!$isSecretRow) {
            return;
        }

        $valueView = $view['value'];
        $view->vars['typed_secret_value_was_discarded'] = $form->isSubmitted() && '' !== (string) $valueView->vars['value'];
        $valueView->vars['value'] = '';
        $valueView->vars['type'] = 'password';

        if ($hasStoredSecretValue) {
            $valueView->vars['attr']['placeholder'] = self::STORED_SECRET_VALUE_PLACEHOLDER;
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => QueryParameterSettings::class,
            'error_bubbling' => false,
            'stored_secret_query_parameter_keys' => [],
        ]);
        $resolver->setAllowedTypes('stored_secret_query_parameter_keys', 'string[]');
    }
}
