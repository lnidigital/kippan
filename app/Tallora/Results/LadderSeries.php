<?php

namespace App\Tallora\Results;

/**
 * The projection, and its lowest point.
 */
final readonly class LadderSeries
{
    /**
     * @param  list<LadderPoint>  $points
     * @param  int  $lowIndex  Index of the first lowest balance; -1 when there are no points.
     */
    public function __construct(
        public array $points,
        public int $lowIndex,
    ) {}

    public function low(): ?LadderPoint
    {
        return $this->points[$this->lowIndex] ?? null;
    }

    public function minCents(): int
    {
        return $this->low()->balanceCents ?? 0;
    }

    public function maxCents(): int
    {
        return $this->points === [] ? 0 : max(array_map(fn (LadderPoint $p) => $p->balanceCents, $this->points));
    }

    public function goesNegative(): bool
    {
        foreach ($this->points as $point) {
            if ($point->balanceCents < 0) {
                return true;
            }
        }

        return false;
    }
}
