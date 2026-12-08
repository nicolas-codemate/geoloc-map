<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\TimeRuleMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'time_rule_definition')]
#[ORM\UniqueConstraint(columns: ['map_definition_id', 'position'])]
class TimeRuleDefinition
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: MapDefinition::class, inversedBy: 'timeRules')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private MapDefinition $mapDefinition;

    #[ORM\Column]
    private int $position;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $days;

    #[ORM\Column(enumType: TimeRuleMode::class)]
    private TimeRuleMode $mode;

    /** @var list<array{startTime: string, endTime: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $timeSlots;

    /**
     * @param list<string>                                    $days
     * @param list<array{startTime: string, endTime: string}> $timeSlots
     */
    public function __construct(
        MapDefinition $mapDefinition,
        int $position,
        array $days,
        TimeRuleMode $mode,
        array $timeSlots,
    ) {
        $this->mapDefinition = $mapDefinition;
        $this->position = $position;
        $this->days = $days;
        $this->mode = $mode;
        $this->timeSlots = $timeSlots;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * @return list<string>
     */
    public function getDays(): array
    {
        return $this->days;
    }

    public function getMode(): TimeRuleMode
    {
        return $this->mode;
    }

    /**
     * @return list<array{startTime: string, endTime: string}>
     */
    public function getTimeSlots(): array
    {
        return $this->timeSlots;
    }
}
