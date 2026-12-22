<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * A whole number the page sends back as it received it. Anything else reads as null, without an error on a field nobody sees.
 */
final class HiddenIntegerType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addModelTransformer(new CallbackTransformer(
            static fn (?int $number): string => null === $number ? '' : (string) $number,
            static fn (?string $submittedNumber): ?int => null !== $submittedNumber && ctype_digit($submittedNumber) ? (int) $submittedNumber : null,
        ));
    }

    public function getParent(): string
    {
        return HiddenType::class;
    }
}
