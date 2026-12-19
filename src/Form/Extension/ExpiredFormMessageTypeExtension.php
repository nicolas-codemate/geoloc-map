<?php

declare(strict_types=1);

namespace App\Form\Extension;

use App\Form\ExpiredFormMessage;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class ExpiredFormMessageTypeExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('csrf_message', ExpiredFormMessage::TEXT);
    }
}
