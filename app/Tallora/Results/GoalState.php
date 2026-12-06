<?php

namespace App\Tallora\Results;

use App\Tallora\Data\Envelope;

/**
 * One goal as of a period: its allowance for every period since it started,
 * less what has been spent from its category. Mirrors the app's GoalState.
 */
final readonly class GoalState
{
    /**
     * @param  int  $periodsSaved  Periods counted so far, the current one included.
     * @param  int  $savedCents  The allowance times $periodsSaved.
     * @param  int  $spentCents  Spent from the goal's category since it started. Never negative.
     * @param  int|null  $periodsToTarget  Periods after this one until the target is reached; 0 when it is; null with no allowance.
     * @param  int|null  $periodsToDate  Periods after this one up to the one holding the target date; null with no date.
     */
    public function __construct(
        public Envelope $envelope,
        public int $periodsSaved,
        public int $savedCents,
        public int $spentCents,
        public ?int $periodsToTarget,
        public ?int $periodsToDate,
    ) {}

    public function targetCents(): int
    {
        return $this->envelope->targetCents ?? 0;
    }

    public function balanceCents(): int
    {
        return $this->savedCents - $this->spentCents;
    }

    public function remainingCents(): int
    {
        return $this->balanceCents() >= $this->targetCents() ? 0 : $this->targetCents() - $this->balanceCents();
    }

    public function isReached(): bool
    {
        return $this->remainingCents() === 0;
    }

    /**
     * 0–1, for the progress bar.
     */
    public function progress(): float
    {
        return $this->targetCents() <= 0 ? 0.0 : max(0.0, min(1.0, $this->balanceCents() / $this->targetCents()));
    }

    /**
     * Null without a date. A goal already reached is on pace.
     */
    public function isOnPace(): ?bool
    {
        if ($this->periodsToDate === null) {
            return null;
        }

        return $this->periodsToTarget !== null && $this->periodsToTarget <= $this->periodsToDate;
    }

    /**
     * What each period from the next one on would need to hold to reach the
     * target by its date, rounded up. Everything left when the date is in this
     * period or past; null without a date.
     */
    public function neededPerPeriodCents(): ?int
    {
        if ($this->periodsToDate === null) {
            return null;
        }

        if ($this->periodsToDate <= 0) {
            return $this->remainingCents();
        }

        return intdiv($this->remainingCents() + $this->periodsToDate - 1, $this->periodsToDate);
    }
}
