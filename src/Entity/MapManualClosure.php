<?php

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\DateTimeUtcReadInDefaultZoneImmutableType;
use App\Repository\MapManualClosureRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Keyed by map name with no foreign key: an import replaces every map row, and the closure of a map that stays in the file must survive it.
 */
#[ORM\Entity(repositoryClass: MapManualClosureRepository::class)]
#[ORM\Table(name: 'map_manual_closure')]
class MapManualClosure
{
    #[ORM\Id]
    #[ORM\Column(length: 255)]
    private string $mapName;

    #[ORM\Column(type: DateTimeUtcReadInDefaultZoneImmutableType::NAME)]
    private DateTimeImmutable $startedAt;

    #[ORM\Column(type: DateTimeUtcReadInDefaultZoneImmutableType::NAME, nullable: true)]
    private ?DateTimeImmutable $reopensAt;

    public function __construct(string $mapName, DateTimeImmutable $startedAt, ?DateTimeImmutable $reopensAt)
    {
        $this->mapName = $mapName;
        $this->startedAt = $startedAt;
        $this->reopensAt = $reopensAt;
    }

    public function closeAgain(DateTimeImmutable $closedAt, ?DateTimeImmutable $reopensAt): void
    {
        $this->startedAt = $closedAt;
        $this->reopensAt = $reopensAt;
    }
}
