<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\FrenchHourFormatter;
use DateTimeInterface;
use Twig\Attribute\AsTwigFilter;

final class FrenchHourFilter
{
    #[AsTwigFilter('french_hour')]
    public function formatInFrench(DateTimeInterface $instant): string
    {
        return FrenchHourFormatter::formatInstant($instant);
    }
}
