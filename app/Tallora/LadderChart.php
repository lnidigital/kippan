<?php

namespace App\Tallora;

use App\Tallora\Results\LadderSeries;

/**
 * The projected balance as SVG geometry, drawn as the step function it is: a
 * balance sits still for days and then jumps on the morning a bill lands, so
 * there are only horizontal runs and vertical risers, never a slope.
 * Mirrors the app's ladder_painter.dart.
 */
final class LadderChart
{
    public const LEFT = 52;

    public const BOTTOM = 22;

    public const TOP = 8;

    public function __construct(
        public readonly LadderSeries $series,
        public readonly int $width = 800,
        public readonly int $height = 220,
    ) {}

    /**
     * The scale's bottom and top in cents. Zero is always in view, so a dip
     * below it reads as one, and a flat line still gets some height.
     *
     * @return array{0: int, 1: int}
     */
    public function range(): array
    {
        $min = min(0, $this->series->minCents());
        $max = max(0, $this->series->maxCents());

        if ($max === $min) {
            $max = $min + 100;
        }

        return [$min, $max];
    }

    public function x(int $index): float
    {
        $days = max(1, count($this->series->points) - 1);

        return round(self::LEFT + ($this->width - self::LEFT - 4) * $index / $days, 2);
    }

    public function y(int $cents): float
    {
        [$min, $max] = $this->range();
        $plot = $this->height - self::BOTTOM - self::TOP;

        return round(self::TOP + $plot * ($max - $cents) / ($max - $min), 2);
    }

    /**
     * The line: across each day at its balance, then straight up or down to the next.
     */
    public function line(): string
    {
        $points = $this->series->points;

        if ($points === []) {
            return '';
        }

        $d = 'M'.$this->x(0).' '.$this->y($points[0]->balanceCents);

        foreach ($points as $i => $point) {
            if ($i === 0) {
                continue;
            }

            $d .= ' H'.$this->x($i).' V'.$this->y($point->balanceCents);
        }

        return $d;
    }

    /**
     * The wash under the line, down to the chart's floor.
     */
    public function area(): string
    {
        $line = $this->line();

        if ($line === '') {
            return '';
        }

        $floor = $this->height - self::BOTTOM;

        return $line.' V'.$floor.' H'.$this->x(0).' Z';
    }

    public function zeroY(): float
    {
        return $this->y(0);
    }

    /**
     * @return list<int> Indices of days with at least one bill or payday.
     */
    public function eventDays(): array
    {
        $days = [];

        foreach ($this->series->points as $i => $point) {
            if ($point->events !== []) {
                $days[] = $i;
            }
        }

        return $days;
    }
}
