<?php

declare(strict_types=1);

namespace App\Model;

final class NewMapStartView
{
    // Center of metropolitan France; zoom level 5 shows the whole country when the picker cannot read its fields
    public const float LATITUDE = 46.6;
    public const float LONGITUDE = 2.4;
    public const int PICKER_FALLBACK_ZOOM_LEVEL = 5;
}
