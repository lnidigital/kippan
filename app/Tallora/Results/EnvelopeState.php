<?php

namespace App\Tallora\Results;

use App\Tallora\Data\Envelope;

/**
 * One envelope as of a budget period.
 */
final readonly class EnvelopeState
{
    /**
     * @param  int  $carriedCents  Brought forward when rollover is on; negative after an overspent period.
     * @param  int  $spentCents  Spent against the category this period. Never negative.
     */
    public function __construct(
        public Envelope $envelope,
        public int $budgetCents,
        public int $carriedCents,
        public int $spentCents,
    ) {}

    public function availableCents(): int
    {
        return $this->budgetCents + $this->carriedCents;
    }

    public function remainingCents(): int
    {
        return $this->availableCents() - $this->spentCents;
    }

    public function isOverspent(): bool
    {
        return $this->remainingCents() < 0;
    }

    /**
     * How full the envelope is drawn: 0 when there is nothing in it, above 1 when overspent.
     */
    public function fill(): float
    {
        return $this->availableCents() <= 0 ? 0.0 : $this->spentCents / $this->availableCents();
    }
}
