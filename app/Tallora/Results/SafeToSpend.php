<?php

namespace App\Tallora\Results;

/**
 * Today's allowance and the numbers it came from, all of which are shown.
 */
final readonly class SafeToSpend
{
    /**
     * @param  int  $poolCents  Every envelope's allowance this period, plus anything carried in.
     * @param  int  $spentCents  Spent against those envelopes so far.
     * @param  int  $committedCents  Bills falling after today and by the end of the period.
     */
    public function __construct(
        public int $poolCents,
        public int $spentCents,
        public int $committedCents,
        public int $daysRemaining,
    ) {}

    public function leftCents(): int
    {
        return $this->poolCents - $this->spentCents - $this->committedCents;
    }

    /**
     * Cents per day, rounded down (toward negative infinity) so it is never optimistic.
     */
    public function perDayCents(): int
    {
        $left = $this->leftCents();

        if ($this->daysRemaining <= 0) {
            return $left;
        }

        $quotient = intdiv($left, $this->daysRemaining);

        return ($left % $this->daysRemaining !== 0 && $left < 0) ? $quotient - 1 : $quotient;
    }
}
