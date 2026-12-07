<?php

namespace App\Tallora\Recurring;

use App\Enums\Cadence;
use App\Tallora\Data\BillRule;
use App\Tallora\Data\Txn;
use App\Tallora\Day;
use App\Tallora\Import\Review;
use App\Tallora\Ledger;
use DateTimeImmutable;

/**
 * The entries that look like past charges of a recurring rule. Entries are
 * not linked to rules, so they are matched: same account, same direction,
 * near a date the rule falls on, and either named like the rule or in its
 * category for about its amount.
 */
final class RuleHistory
{
    /** How far, in days, a charge can land from the rule's date. Banks post late; months are short. */
    private const DATE_SLACK = 3;

    /** How far a charge in the rule's category can be from its amount and still count. */
    private const AMOUNT_TOLERANCE = 0.25;

    private const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    public function __construct(private readonly Ledger $ledger) {}

    /**
     * Up to $limit past charges, newest first, up to and including today.
     *
     * @return list<Txn>
     */
    public function charges(BillRule $rule, int $limit = 12): array
    {
        $name = explode(' ', Review::merchantKey($rule->name))[0];
        $out = [];

        foreach ($this->ledger->txns() as $t) {
            if ($t->transferId !== null
                || $t->accountId !== $rule->accountId
                || ($t->amountCents < 0) !== ($rule->amountCents < 0)
                || $t->date > $this->ledger->today
                || ! $this->onSchedule($rule, $t->date)) {
                continue;
            }

            $named = $name !== '' && explode(' ', Review::merchantKey($t->note))[0] === $name;
            $likeIt = $rule->categoryId !== null
                && $t->categoryId === $rule->categoryId
                && abs($t->amountCents - $rule->amountCents) <= abs($rule->amountCents) * self::AMOUNT_TOLERANCE;

            if ($named || $likeIt) {
                $out[] = $t;

                if (count($out) >= $limit) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * The next few dates the rule falls on, from tomorrow.
     *
     * @return list<DateTimeImmutable>
     */
    public function nextDates(BillRule $rule, int $count = 3): array
    {
        $from = Day::plus($this->ledger->today, 1);
        $dates = array_map(fn ($o) => $o->date, $this->ledger->engine()->occurrences($rule, $from, Day::plus($from, 800)));

        return array_slice($dates, 0, $count);
    }

    /** "Monthly on the 1st", "Every Friday", "Every 5 May". */
    public static function cadenceText(BillRule $rule): string
    {
        return match ($rule->cadence) {
            Cadence::Weekly => __('Every :day', ['day' => self::WEEKDAYS[max(1, min(7, $rule->anchorDay)) - 1]]),
            Cadence::Monthly => __('Monthly on the :day', ['day' => self::ordinal($rule->anchorDay)]),
            Cadence::Yearly => __('Every :day :month', ['day' => $rule->anchorDay, 'month' => self::MONTHS[max(1, min(12, $rule->anchorMonth)) - 1]]),
        };
    }

    public static function ordinal(int $day): string
    {
        if ($day % 100 >= 11 && $day % 100 <= 13) {
            return $day.'th';
        }

        return $day.match ($day % 10) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };
    }

    /** Whether $date is within a few days of a date the rule falls on. */
    private function onSchedule(BillRule $rule, DateTimeImmutable $date): bool
    {
        if ($rule->cadence === Cadence::Weekly) {
            $gap = abs(Day::weekday($date) - $rule->anchorDay);

            return min($gap, 7 - $gap) <= 1;
        }

        // The nearest date the rule would fall on: this month's, last month's or next month's.
        foreach ([-1, 0, 1] as $shift) {
            $month = $date->modify('first day of this month')->modify("$shift month");
            $year = Day::year($month);
            $m = Day::month($month);

            if ($rule->cadence === Cadence::Yearly && $m !== $rule->anchorMonth) {
                continue;
            }

            $due = Day::make($year, $m, min($rule->anchorDay, Day::daysInMonth($year, $m)));

            if (abs(Day::between($due, $date)) <= self::DATE_SLACK) {
                return true;
            }
        }

        return false;
    }
}
