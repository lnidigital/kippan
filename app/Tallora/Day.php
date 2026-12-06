<?php

namespace App\Tallora;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Calendar days, never instants: every date in the ledger is a day.
 *
 * Days are midnight UTC, so no timezone or daylight-saving change can move a
 * day count. {@see make()} normalizes out-of-range parts exactly as the app's
 * `DateTime(y, m, d)` does: month 0 is December of the year before, day 0 is
 * the last day of the month before. The engine relies on that.
 */
final class Day
{
    public static function make(int $year, int $month, int $day): DateTimeImmutable
    {
        return (new DateTimeImmutable('1970-01-01', new DateTimeZone('UTC')))->setDate($year, $month, $day);
    }

    /**
     * `2026-09-01` to a day.
     */
    public static function parse(string $date): DateTimeImmutable
    {
        [$year, $month, $day] = array_map('intval', explode('-', substr($date, 0, 10)));

        return self::make($year, $month, $day);
    }

    /**
     * The calendar date of any date-time, as written, ignoring its time.
     */
    public static function only(DateTimeInterface $date): DateTimeImmutable
    {
        return self::parse($date->format('Y-m-d'));
    }

    public static function plus(DateTimeImmutable $date, int $days): DateTimeImmutable
    {
        return self::make(self::year($date), self::month($date), self::day($date) + $days);
    }

    /**
     * Whole days from $a to $b, negative when $b is earlier.
     */
    public static function between(DateTimeImmutable $a, DateTimeImmutable $b): int
    {
        return intdiv($b->getTimestamp() - $a->getTimestamp(), 86400);
    }

    public static function encode(DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d');
    }

    public static function year(DateTimeImmutable $date): int
    {
        return (int) $date->format('Y');
    }

    public static function month(DateTimeImmutable $date): int
    {
        return (int) $date->format('n');
    }

    public static function day(DateTimeImmutable $date): int
    {
        return (int) $date->format('j');
    }

    /**
     * 1 for Monday through 7 for Sunday.
     */
    public static function weekday(DateTimeImmutable $date): int
    {
        return (int) $date->format('N');
    }

    /**
     * The last day number of the month: 28 to 31.
     */
    public static function daysInMonth(int $year, int $month): int
    {
        return self::day(self::make($year, $month + 1, 0));
    }
}
