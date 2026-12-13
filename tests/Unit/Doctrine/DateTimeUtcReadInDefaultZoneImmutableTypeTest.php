<?php

declare(strict_types=1);

namespace App\Tests\Unit\Doctrine;

use App\Doctrine\DateTimeUtcReadInDefaultZoneImmutableType;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\TestCase;

class DateTimeUtcReadInDefaultZoneImmutableTypeTest extends TestCase
{
    private DateTimeUtcReadInDefaultZoneImmutableType $type;

    private SQLitePlatform $platform;

    protected function setUp(): void
    {
        $this->type = new DateTimeUtcReadInDefaultZoneImmutableType();
        $this->platform = new SQLitePlatform();
    }

    public function testWinterInstantIsReadInTheDefaultZone(): void
    {
        $instant = $this->type->convertToPHPValue('2026-12-12 09:00:00', $this->platform);

        $this->assertInstanceOf(DateTimeImmutable::class, $instant);
        $this->assertSame('Europe/Paris', $instant->getTimezone()->getName());
        $this->assertSame('2026-12-12T10:00:00+01:00', $instant->format('c'));
    }

    public function testSummerInstantIsReadInTheDefaultZone(): void
    {
        $instant = $this->type->convertToPHPValue('2026-07-12 08:00:00', $this->platform);

        $this->assertSame('2026-07-12T10:00:00+02:00', $instant?->format('c'));
    }

    public function testNullIsReadAsNull(): void
    {
        $this->assertNull($this->type->convertToPHPValue(null, $this->platform));
    }

    public function testInstantIsWrittenInUtc(): void
    {
        $instant = new DateTimeImmutable('2026-12-12 10:00:00', new DateTimeZone('Europe/Paris'));

        $this->assertSame('2026-12-12 09:00:00', $this->type->convertToDatabaseValue($instant, $this->platform));
    }
}
