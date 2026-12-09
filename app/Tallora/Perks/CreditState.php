<?php

namespace App\Tallora\Perks;

use App\Models\CardPerk;
use DateTimeImmutable;

/**
 * Where one statement credit stands in its current period.
 */
final readonly class CreditState
{
    public function __construct(
        public CardPerk $perk,
        public string $cardName,
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public int $usedCents,
        public int $daysLeft,
        public bool $tracked,
        /** @var list<string> Entries that used the credit this period, oldest first. */
        public array $matched = [],
    ) {}

    public function amountCents(): int
    {
        return (int) $this->perk->amount_cents;
    }

    /** What still counts toward the credit: never below nothing. */
    public function leftCents(): int
    {
        return max(0, $this->amountCents() - $this->usedCents);
    }

    public function fraction(): float
    {
        return $this->amountCents() > 0 ? min(1, $this->usedCents / $this->amountCents()) : 0;
    }

    /**
     * Money still on the table close to the reset: a week for a monthly
     * credit, a month for anything longer.
     */
    public function endingSoon(): bool
    {
        $window = $this->perk->cadence === 'monthly' ? 7 : 30;

        return $this->tracked && $this->leftCents() > 0 && $this->daysLeft <= $window;
    }
}
