<?php

declare(strict_types=1);

namespace App\Twig;

use Symfony\Component\Form\FormView;
use Twig\Attribute\AsTwigFunction;

/**
 * Lists every error of a submitted form, in page order, with the id of the element a link must reach.
 */
final class FormErrorSummary
{
    /**
     * @return list<FormErrorSummaryEntry>
     */
    #[AsTwigFunction('form_error_summary_entries')]
    public function listEntries(FormView $formView): array
    {
        $entries = [];
        $this->collectEntries($formView, '', $entries);

        return $entries;
    }

    /**
     * @param list<FormErrorSummaryEntry> $entries
     */
    private function collectEntries(FormView $formView, string $rowPrefix, array &$entries): void
    {
        $fieldId = $formView->vars['id'];
        $isCompoundWithRenderedErrorList = $formView->vars['compound'] && !($formView->vars['expanded'] ?? false);
        $labelPrefix = self::buildLabelPrefix($formView->vars['label'] ?? null);

        $errorNumber = 0;
        foreach ($formView->vars['errors'] as $formError) {
            ++$errorNumber;
            $targetId = $isCompoundWithRenderedErrorList ? $fieldId . '_error' . $errorNumber : $fieldId;
            $entries[] = new FormErrorSummaryEntry($targetId, $rowPrefix . $labelPrefix . $formError->getMessage());
        }

        $collectionEntryName = $formView->vars['error_summary_entry_name'] ?? null;
        $childPosition = 0;
        foreach ($formView->children as $childView) {
            ++$childPosition;
            $childRowPrefix = null === $collectionEntryName ? $rowPrefix : $rowPrefix . $collectionEntryName . ' ' . $childPosition . ' – ';
            $this->collectEntries($childView, $childRowPrefix, $entries);
        }
    }

    public static function buildLabelPrefix(mixed $label): string
    {
        if (!is_string($label) || '' === $label) {
            return '';
        }

        $labelWithoutFinalPeriod = rtrim($label, '.');

        return $labelWithoutFinalPeriod . " : ";
    }
}
