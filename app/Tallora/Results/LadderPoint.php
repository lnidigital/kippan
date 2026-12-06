<?php

namespace App\Tallora\Results;

use DateTimeImmutable;

/**
 * One day of the projected balance, and what moved it.
 */
final readonly class LadderPoint
{
    /**
     * @param  list<BillOccurrence>  $events  In the order they were applied; empty on flat days.
     */
    public function __construct(
        public DateTimeImmutable $date,
        public int $balanceCents,
        public array $events,
    ) {}
}
