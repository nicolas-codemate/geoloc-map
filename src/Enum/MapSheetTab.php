<?php

declare(strict_types=1);

namespace App\Enum;

enum MapSheetTab: string
{
    case Settings = 'settings';
    case GeolocatedObjects = 'geolocated_objects';
    case TimeRules = 'time_rules';

    public function getRouteName(): string
    {
        return match ($this) {
            self::Settings => 'admin_map_edit',
            self::GeolocatedObjects => 'admin_map_geolocated_objects',
            self::TimeRules => 'admin_map_time_rules',
        };
    }

    public function getSourceStatesRouteName(): string
    {
        return match ($this) {
            self::Settings, self::TimeRules => 'admin_map_sources_state',
            self::GeolocatedObjects => 'admin_map_source_states',
        };
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Settings => 'Réglages',
            self::GeolocatedObjects => 'Objets géolocalisés',
            self::TimeRules => 'Règles horaires',
        };
    }
}
