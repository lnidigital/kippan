<?php

namespace App\Tallora;

use DateTimeImmutable;

/**
 * The window a budget is measured over: a calendar month shifted to start on
 * the user's chosen day. A period starting on the 25th runs 25 Aug – 24 Sep
 * and is named for September, where most of it falls.
 *
 * The start day is limited to 1–28 so every month has one.
 */
final readonly class BudgetPeriod
{
    public const MIN_START_DAY = 1;

    public const MAX_START_DAY = 28;

    /**
     * @param  DateTimeImmutable  $start  First day, inclusive.
     * @param  DateTimeImmutable  $end  Last day, inclusive.
     */
    public function __construct(
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
    ) {}

    /**
     * The period containing $date for a budget that starts on $startDay.
     */
    public static function containing(DateTimeImmutable $date, int $startDay): self
    {
        $date = Day::only($date);
        $anchor = max(self::MIN_START_DAY, min(self::MAX_START_DAY, $startDay));

        // The period starts this month on or after the anchor day, otherwise last month.
        $start = Day::day($date) >= $anchor
            ? Day::make(Day::year($date), Day::month($date), $anchor)
            : Day::make(Day::year($date), Day::month($date) - 1, $anchor);

        return new self($start, Day::plus(Day::make(Day::year($start), Day::month($start) + 1, $anchor), -1));
    }

    /**
     * Whole days in the period.
     */
    public function length(): int
    {
        return Day::between($this->start, $this->end) + 1;
    }

    public function contains(DateTimeImmutable $date): bool
    {
        $day = Day::only($date);

        return $day >= $this->start && $day <= $this->end;
    }

    /**
     * Days from $today to the end, inclusive, never less than 1: it is a divisor.
     */
    public function daysRemainingFrom(DateTimeImmutable $today): int
    {
        $today = Day::only($today);

        if ($today > $this->end) {
            return 1;
        }

        if ($today < $this->start) {
            return $this->length();
        }

        return Day::between($today, $this->end) + 1;
    }

    /**
     * The first of the month the period is named for.
     */
    public function labelMonth(): DateTimeImmutable
    {
        return Day::day($this->start) === 1
            ? Day::make(Day::year($this->start), Day::month($this->start), 1)
            : Day::make(Day::year($this->end), Day::month($this->end), 1);
    }

    public function next(): self
    {
        $anchor = Day::day($this->start);
        $start = Day::make(Day::year($this->start), Day::month($this->start) + 1, $anchor);

        return new self($start, Day::plus(Day::make(Day::year($start), Day::month($start) + 1, $anchor), -1));
    }

    public function previous(): self
    {
        $anchor = Day::day($this->start);
        $start = Day::make(Day::year($this->start), Day::month($this->start) - 1, $anchor);

        return new self($start, Day::plus(Day::make(Day::year($start), Day::month($start) + 1, $anchor), -1));
    }

    public function equals(self $other): bool
    {
        return $this->start == $other->start && $this->end == $other->end;
    }
}
