<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Entity\MapDefinition;
use App\Enum\TimeRuleMode;
use Symfony\Component\Validator\Constraints as Assert;

final class TimeRulesSettings
{
    /** @var array<int|string, TimeRuleSettings> */
    #[Assert\Valid]
    public array $timeRules = [];

    /**
     * An import or a restore stores a new map under the same name, with a new id: this one tells which map the page showed.
     */
    public ?int $displayedMapId = null;

    public ?int $timeRulesVersion = null;

    public static function fromMapDefinition(MapDefinition $mapDefinition): self
    {
        $timeRulesSettings = new self();
        $timeRulesSettings->displayedMapId = $mapDefinition->getId();
        $timeRulesSettings->timeRulesVersion = $mapDefinition->getTimeRulesVersion();

        foreach ($mapDefinition->getTimeRules() as $timeRuleDefinition) {
            $timeRulesSettings->timeRules[] = TimeRuleSettings::fromTimeRuleDefinition($timeRuleDefinition);
        }

        return $timeRulesSettings;
    }

    /**
     * @return list<array{days: list<string>, mode: TimeRuleMode, timeSlots: list<array{startTime: string, endTime: string}>}>
     */
    public function toTimeRuleValues(): array
    {
        return array_values(array_map(
            static fn (TimeRuleSettings $timeRuleSettings): array => $timeRuleSettings->toTimeRuleValues(),
            $this->timeRules,
        ));
    }

    /**
     * @return array<int|string, list<string>>
     */
    public function getPivotDaysOfEachRule(): array
    {
        return array_map(
            static fn (TimeRuleSettings $timeRuleSettings): array => $timeRuleSettings->getPivotDays(),
            $this->timeRules,
        );
    }
}
