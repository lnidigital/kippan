<?php

namespace App\Tallora\Recurring;

use App\Enums\Cadence;
use DateTimeImmutable;

/**
 * A charge (or payment in) that repeats in the user's entries: either one
 * with no recurring rule yet, or one whose rule has the old price.
 */
final readonly class Suggestion
{
    public const NEW = 'new';

    public const PRICE = 'price';

    /**
     * @param  string  $kind  {@see self::NEW} or {@see self::PRICE}.
     * @param  int  $amountCents  The latest charge, spending negative.
     * @param  int|null  $previousCents  The charge before it when the price changed, or the rule's amount for {@see self::PRICE}.
     * @param  int  $anchorDay  Weekday 1–7 for weekly, day of month otherwise.
     * @param  string|null  $ruleId  The rule to update, for {@see self::PRICE}.
     */
    public function __construct(
        public string $key,
        public string $kind,
        public string $name,
        public string $accountId,
        public ?string $categoryId,
        public int $amountCents,
        public ?int $previousCents,
        public Cadence $cadence,
        public int $anchorDay,
        public int $anchorMonth,
        public int $count,
        public DateTimeImmutable $firstDate,
        public DateTimeImmutable $lastDate,
        public ?DateTimeImmutable $nextDate,
        public ?string $ruleId = null,
    ) {}

    public function priceChanged(): bool
    {
        return $this->previousCents !== null && $this->previousCents !== $this->amountCents;
    }
}
