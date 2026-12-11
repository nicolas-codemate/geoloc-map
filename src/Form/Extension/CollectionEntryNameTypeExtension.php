<?php

declare(strict_types=1);

namespace App\Form\Extension;

use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Names the rows of a collection in the error summary, so that two rows refused for the same reason give two
 * different link texts: "Règle de priorité 2 – Créneaux horaires : …".
 */
final class CollectionEntryNameTypeExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [CollectionType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->define('error_summary_entry_name')
            ->default(null)
            ->allowedTypes('null', 'string')
            ->info('Name of a row, followed by its position, before the errors of that row in the error summary.');
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['error_summary_entry_name'] = $options['error_summary_entry_name'];
    }
}
