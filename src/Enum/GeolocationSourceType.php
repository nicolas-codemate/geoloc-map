<?php

declare(strict_types=1);

namespace App\Enum;

enum GeolocationSourceType: string
{
    case Http = 'http';
    case Sandbox = 'sandbox';

    public function getFrenchLabel(): string
    {
        return match ($this) {
            self::Http => 'Source HTTP',
            self::Sandbox => 'Simulation',
        };
    }

    public function isSandboxEnabled(): bool
    {
        return match ($this) {
            self::Http => false,
            self::Sandbox => true,
        };
    }

    public function isHttp(): bool
    {
        return match ($this) {
            self::Http => true,
            self::Sandbox => false,
        };
    }

    public static function fromSandboxEnabled(bool $sandboxEnabled): self
    {
        return $sandboxEnabled ? self::Sandbox : self::Http;
    }
}
