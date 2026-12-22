<?php

declare(strict_types=1);

namespace App\Model;

final readonly class WallClockIntervalList
{
    /**
     * @var list<WallClockInterval> sorted, the overlapping or touching ones merged
     */
    public array $wallClockIntervals;

    /**
     * @param list<WallClockInterval> $wallClockIntervals in any order
     */
    public function __construct(array $wallClockIntervals)
    {
        $this->wallClockIntervals = self::sortAndMerge($wallClockIntervals);
    }

    /**
     * The skipped minutes are never lived, so they are removed. A day open on both sides of the jump stays one
     * continuous period, so then they are shown open: 01:00-02:10 and 02:40-18:00 on 29/03/2026 read 1h à 18h. A jump
     * that ends the day leaves no minute after it: a day open just before stays open to its end.
     */
    public function applySkippedMinutes(WallClockInterval $skippedMinutes): self
    {
        $firstSkippedMinute = $skippedMinutes->startMinute;
        $firstMinuteAfterTheJump = $skippedMinutes->endMinute;
        $isOpenBeforeTheJump = $this->isMinuteOpen($firstSkippedMinute - 1);
        $isOpenAfterTheJump = WallClockInterval::MINUTES_PER_DAY === $firstMinuteAfterTheJump || $this->isMinuteOpen($firstMinuteAfterTheJump);
        if ($isOpenBeforeTheJump && $isOpenAfterTheJump) {
            return new self([...$this->wallClockIntervals, $skippedMinutes]);
        }

        $remainingIntervals = [];
        foreach ($this->wallClockIntervals as $wallClockInterval) {
            if ($wallClockInterval->startMinute < $firstSkippedMinute) {
                $remainingIntervals[] = new WallClockInterval($wallClockInterval->startMinute, min($wallClockInterval->endMinute, $firstSkippedMinute));
            }

            if ($wallClockInterval->endMinute > $firstMinuteAfterTheJump) {
                $remainingIntervals[] = new WallClockInterval(max($wallClockInterval->startMinute, $firstMinuteAfterTheJump), $wallClockInterval->endMinute);
            }
        }

        return new self($remainingIntervals);
    }

    private function isMinuteOpen(int $minuteOfDay): bool
    {
        foreach ($this->wallClockIntervals as $wallClockInterval) {
            if ($wallClockInterval->contains($minuteOfDay)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<WallClockInterval> $wallClockIntervals
     *
     * @return list<WallClockInterval>
     */
    private static function sortAndMerge(array $wallClockIntervals): array
    {
        usort($wallClockIntervals, static fn (WallClockInterval $first, WallClockInterval $second): int => $first->startMinute <=> $second->startMinute);

        $mergedIntervals = [];
        foreach ($wallClockIntervals as $wallClockInterval) {
            $lastIndex = array_key_last($mergedIntervals);
            if (null !== $lastIndex && $wallClockInterval->startMinute <= $mergedIntervals[$lastIndex]->endMinute) {
                $mergedIntervals[$lastIndex] = new WallClockInterval(
                    $mergedIntervals[$lastIndex]->startMinute,
                    max($mergedIntervals[$lastIndex]->endMinute, $wallClockInterval->endMinute),
                );
                continue;
            }

            $mergedIntervals[] = $wallClockInterval;
        }

        return $mergedIntervals;
    }
}
