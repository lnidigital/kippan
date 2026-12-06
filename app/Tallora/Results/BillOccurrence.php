<?php

namespace App\Tallora\Results;

use App\Tallora\Data\BillRule;
use DateTimeImmutable;

/**
 * One date a recurring rule falls on.
 */
final readonly class BillOccurrence
{
    public function __construct(
        public DateTimeImmutable $date,
        public BillRule $rule,
    ) {}

    public function amountCents(): int
    {
        return $this->rule->amountCents;
    }

    public function isOutflow(): bool
    {
        return $this->rule->amountCents < 0;
    }
}
