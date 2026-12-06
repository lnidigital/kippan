<?php

namespace App\Tallora;

use App\Enums\Cadence;
use App\Enums\TransactionKind;
use App\Tallora\Data\Account;
use App\Tallora\Data\BillRule;
use App\Tallora\Data\Envelope;
use App\Tallora\Data\Txn;
use App\Tallora\Results\BillOccurrence;
use App\Tallora\Results\EnvelopeState;
use App\Tallora\Results\GoalState;
use App\Tallora\Results\LadderPoint;
use App\Tallora\Results\LadderSeries;
use App\Tallora\Results\SafeToSpend;
use App\Tallora\Results\TreeCell;
use DateTimeImmutable;

/**
 * Everything the ledger derives: envelope balances, today's allowance, bill
 * dates, account balances, the balance projection and the treemap layout.
 *
 * A port of the app's `cashflow_engine.dart`, kept line for line so the web
 * and the phone always show the same figures. `CashflowParityTest` runs this
 * against results produced by the Dart engine; change one and the other must
 * follow.
 *
 * Nothing here is stored and nothing reads a clock: every method is a pure
 * function of its arguments.
 */
final class CashflowEngine
{
    /**
     * How many periods back a rollover chain is followed.
     */
    public const ROLLOVER_LOOKBACK = 12;

    /** How far back a goal counts, in periods: a guard against a corrupt start date. */
    public const GOAL_PERIOD_LIMIT = 600;

    // ── Recurring rules → dates ─────────────────────────────────────────────

    /**
     * Every date $rule falls on within [$from, $to], inclusive.
     *
     * A rule anchored on the 31st falls on the 30th in April and the 28th in
     * February, then back on the 31st in May: the clamp happens per month.
     *
     * @return list<BillOccurrence>
     */
    public function occurrences(BillRule $rule, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if ($rule->paused) {
            return [];
        }

        $start = Day::only($from);
        $end = Day::only($to);

        if ($end < $start) {
            return [];
        }

        $ruleStart = Day::only($rule->startsOn);
        $ruleEnd = $rule->endsOn === null ? null : Day::only($rule->endsOn);

        $out = [];

        $emit = function (DateTimeImmutable $d) use ($start, $end, $ruleStart, $ruleEnd, $rule, &$out): void {
            if ($d < $start || $d > $end || $d < $ruleStart || ($ruleEnd !== null && $d > $ruleEnd)) {
                return;
            }

            $out[] = new BillOccurrence($d, $rule);
        };

        switch ($rule->cadence) {
            case Cadence::Weekly:
                $weekday = max(1, min(7, $rule->anchorDay));
                // The first matching weekday on or after the window start, then a week at a time.
                $d = Day::plus($start, ($weekday - Day::weekday($start) + 7) % 7);

                while ($d <= $end) {
                    $emit($d);
                    $d = Day::plus($d, 7);
                }

                break;

            case Cadence::Monthly:
                // A month early: a window opening mid-month must still see this month's date.
                $cursor = Day::make(Day::year($start), Day::month($start) - 1, 1);
                $limit = Day::make(Day::year($end), Day::month($end) + 1, 1);

                while ($cursor < $limit) {
                    $emit(self::clampToMonth(Day::year($cursor), Day::month($cursor), $rule->anchorDay));
                    $cursor = Day::make(Day::year($cursor), Day::month($cursor) + 1, 1);
                }

                break;

            case Cadence::Yearly:
                $month = max(1, min(12, $rule->anchorMonth));

                for ($year = Day::year($start) - 1; $year <= Day::year($end) + 1; $year++) {
                    $emit(self::clampToMonth($year, $month, $rule->anchorDay));
                }

                break;
        }

        return self::byDate($out);
    }

    /**
     * Every occurrence of every rule in the window, ordered by date. Same-day
     * occurrences keep the order of $rules.
     *
     * @param  iterable<BillRule>  $rules
     * @return list<BillOccurrence>
     */
    public function allOccurrences(iterable $rules, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $out = [];

        foreach ($rules as $rule) {
            array_push($out, ...$this->occurrences($rule, $from, $to));
        }

        return self::byDate($out);
    }

    /**
     * The $day-th of the month, or its last day when the month is shorter.
     */
    private static function clampToMonth(int $year, int $month, int $day): DateTimeImmutable
    {
        return Day::make($year, $month, max(1, min(Day::daysInMonth($year, $month), $day)));
    }

    /**
     * @param  list<BillOccurrence>  $occurrences
     * @return list<BillOccurrence>
     */
    private static function byDate(array $occurrences): array
    {
        // usort is stable, so same-day occurrences keep their order.
        usort($occurrences, fn (BillOccurrence $a, BillOccurrence $b) => $a->date <=> $b->date);

        return $occurrences;
    }

    // ── Envelopes ───────────────────────────────────────────────────────────

    /**
     * What was spent against $categoryId inside $period. Only expenses count:
     * income and transfers never eat an envelope.
     *
     * @param  iterable<Txn>  $txns
     */
    public function spentInPeriod(string $categoryId, BudgetPeriod $period, iterable $txns): int
    {
        $total = 0;

        foreach ($txns as $t) {
            if ($t->kind === TransactionKind::Expense && $t->categoryId === $categoryId && $period->contains($t->date)) {
                $total += abs($t->amountCents);
            }
        }

        return $total;
    }

    /**
     * The envelope as of $period, following the rollover chain backwards.
     *
     * The chain starts at whichever is later: ROLLOVER_LOOKBACK periods ago,
     * or the period holding the earliest transaction of any kind. Overspending
     * carries forward as a debt; it is not forgiven.
     *
     * @param  iterable<Txn>  $txns
     */
    public function envelopeState(Envelope $envelope, BudgetPeriod $period, iterable $txns): EnvelopeState
    {
        $txns = is_array($txns) ? $txns : iterator_to_array($txns, false);
        $spent = $this->spentInPeriod($envelope->categoryId, $period, $txns);

        if (! $envelope->rollover) {
            return new EnvelopeState($envelope, $envelope->budgetCents, 0, $spent);
        }

        $earliest = null;

        foreach ($txns as $t) {
            if ($earliest === null || $t->date < $earliest) {
                $earliest = $t->date;
            }
        }

        $chainStart = $period;

        for ($i = 0; $i < self::ROLLOVER_LOOKBACK; $i++) {
            $previous = $chainStart->previous();

            if ($earliest !== null && $previous->end < Day::only($earliest)) {
                break;
            }

            $chainStart = $previous;
        }

        $carry = 0;

        for ($p = $chainStart; $p->start < $period->start; $p = $p->next()) {
            $carry += $envelope->budgetCents - $this->spentInPeriod($envelope->categoryId, $p, $txns);
        }

        return new EnvelopeState($envelope, $envelope->budgetCents, $carry, $spent);
    }

    // ── Goals ───────────────────────────────────────────────────────────────

    /**
     * A goal as of $period: its allowance for every period from the one it
     * started in up to $period, less everything spent from its category since.
     * Spending after $period ends is not counted.
     *
     * @param  iterable<Txn>  $txns
     */
    public function goalState(Envelope $envelope, BudgetPeriod $period, int $periodStartDay, iterable $txns): GoalState
    {
        $start = BudgetPeriod::containing($envelope->startsOn ?? $period->start, $periodStartDay);

        $periods = 0;

        for ($p = $start; $p->start <= $period->start && $periods < self::GOAL_PERIOD_LIMIT; $p = $p->next()) {
            $periods++;
        }

        $spent = 0;

        foreach ($txns as $t) {
            if ($t->kind !== TransactionKind::Expense || $t->categoryId !== $envelope->categoryId) {
                continue;
            }

            $day = Day::only($t->date);

            if ($day < $start->start || $day > $period->end) {
                continue;
            }

            $spent += abs($t->amountCents);
        }

        $saved = $envelope->budgetCents * $periods;
        $remaining = ($envelope->targetCents ?? 0) - ($saved - $spent);
        $toTarget = match (true) {
            $remaining <= 0 => 0,
            $envelope->budgetCents <= 0 => null,
            default => intdiv($remaining + $envelope->budgetCents - 1, $envelope->budgetCents),
        };

        $toDate = null;

        if ($envelope->targetDate !== null) {
            $last = BudgetPeriod::containing($envelope->targetDate, $periodStartDay);
            $toDate = 0;

            for ($p = $period; $p->start < $last->start && $toDate < self::GOAL_PERIOD_LIMIT; $p = $p->next()) {
                $toDate++;
            }
        }

        return new GoalState($envelope, $periods, $saved, $spent, $toTarget, $toDate);
    }

    // ── Safe to spend ───────────────────────────────────────────────────────

    /**
     * Today's allowance and the numbers behind it, or null when there is not
     * a single envelope to budget from. Goals are left out: their money is for later.
     *
     * Committed means bills falling strictly after today: one due today is
     * left out so it is not subtracted twice on the day it is paid and entered.
     *
     * @param  iterable<Envelope>  $envelopes
     * @param  iterable<BillRule>  $bills
     * @param  iterable<Txn>  $txns
     */
    public function safeToSpend(
        DateTimeImmutable $today,
        BudgetPeriod $period,
        iterable $envelopes,
        iterable $bills,
        iterable $txns,
    ): ?SafeToSpend {
        $envelopes = is_array($envelopes) ? $envelopes : iterator_to_array($envelopes, false);
        $txns = is_array($txns) ? $txns : iterator_to_array($txns, false);

        // A goal's money is for later: neither available today nor reduced by what is spent from it.
        $envelopes = array_values(array_filter($envelopes, fn (Envelope $e) => ! $e->isGoal()));

        if ($envelopes === []) {
            return null;
        }

        $pool = 0;
        $spent = 0;

        foreach ($envelopes as $envelope) {
            $state = $this->envelopeState($envelope, $period, $txns);
            $pool += $state->availableCents();
            $spent += $state->spentCents;
        }

        $dayAfterToday = Day::plus(Day::only($today), 1);
        $committed = 0;

        if ($dayAfterToday <= $period->end) {
            foreach ($this->allOccurrences($bills, $dayAfterToday, $period->end) as $o) {
                if ($o->isOutflow()) {
                    $committed += abs($o->amountCents());
                }
            }
        }

        return new SafeToSpend($pool, $spent, $committed, $period->daysRemainingFrom($today));
    }

    // ── Balances and the ladder ─────────────────────────────────────────────

    /**
     * What the account opened with plus everything on it.
     *
     * @param  iterable<Txn>  $txns
     */
    public function accountBalance(Account $account, iterable $txns): int
    {
        $total = $account->openingCents;

        foreach ($txns as $t) {
            if ($t->accountId === $account->id) {
                $total += $t->amountCents;
            }
        }

        return $total;
    }

    /**
     * Every account that is not archived, added together. Transfers cancel out.
     *
     * @param  iterable<Account>  $accounts
     * @param  iterable<Txn>  $txns
     */
    public function totalBalance(iterable $accounts, iterable $txns): int
    {
        $txns = is_array($txns) ? $txns : iterator_to_array($txns, false);
        $total = 0;

        foreach ($accounts as $account) {
            if (! $account->archived) {
                $total += $this->accountBalance($account, $txns);
            }
        }

        return $total;
    }

    /**
     * The projected balance: today, then one point per day for $days days,
     * stepping on the days bills fall.
     *
     * @param  iterable<BillRule>  $bills
     */
    public function ladder(int $startingCents, DateTimeImmutable $today, int $days, iterable $bills): LadderSeries
    {
        $start = Day::only($today);
        $end = Day::plus($start, $days);

        $byDay = [];

        foreach ($this->allOccurrences($bills, Day::plus($start, 1), $end) as $o) {
            $byDay[Day::encode($o->date)][] = $o;
        }

        $points = [new LadderPoint($start, $startingCents, [])];
        $balance = $startingCents;

        for ($i = 1; $i <= $days; $i++) {
            $d = Day::plus($start, $i);
            $events = $byDay[Day::encode($d)] ?? [];

            foreach ($events as $o) {
                $balance += $o->amountCents();
            }

            $points[] = new LadderPoint($d, $balance, $events);
        }

        $lowIndex = 0;

        for ($i = 1; $i < count($points); $i++) {
            if ($points[$i]->balanceCents < $points[$lowIndex]->balanceCents) {
                $lowIndex = $i;
            }
        }

        return new LadderSeries($points, $lowIndex);
    }

    // ── Treemap ─────────────────────────────────────────────────────────────

    /**
     * Squarified treemap layout (Bruls, Huizing & van Wijk, 2000): area in
     * proportion to value, rectangles as close to square as possible. Zero and
     * negative values are dropped.
     *
     * @param  list<array{id: string, value: float|int}>  $items
     * @return list<TreeCell>
     */
    public function squarify(array $items, float $width, float $height): array
    {
        $live = array_values(array_filter($items, fn (array $i) => $i['value'] > 0));
        usort($live, fn (array $a, array $b) => $b['value'] <=> $a['value']);

        if ($live === [] || $width <= 0 || $height <= 0) {
            return [];
        }

        $total = array_sum(array_map(fn (array $i) => (float) $i['value'], $live));
        $scale = ($width * $height) / $total;

        $queue = array_map(fn (array $i) => [
            'id' => $i['id'],
            'value' => (float) $i['value'],
            'area' => (float) $i['value'] * $scale,
        ], $live);

        $out = [];
        $x = 0.0;
        $y = 0.0;
        $w = $width;
        $h = $height;
        $index = 0;

        while ($index < count($queue)) {
            $side = $w < $h ? $w : $h;
            $row = [];
            $rowSum = 0.0;

            while ($index < count($queue)) {
                $candidate = $queue[$index];
                $next = $rowSum + $candidate['area'];

                if ($row !== [] && self::worst($row, $rowSum, $side) <= self::worst([...$row, $candidate], $next, $side)) {
                    break;
                }

                $row[] = $candidate;
                $rowSum = $next;
                $index++;
            }

            // Lay the row across the shorter side, then shrink the free space.
            $thickness = $side <= 0 ? 0.0 : $rowSum / $side;

            if ($w < $h) {
                $cx = $x;

                foreach ($row as $cell) {
                    $cw = $thickness <= 0 ? 0.0 : $cell['area'] / $thickness;
                    $out[] = new TreeCell($cell['id'], $cell['value'], $cx, $y, $cw, $thickness);
                    $cx += $cw;
                }

                $y += $thickness;
                $h -= $thickness;
            } else {
                $cy = $y;

                foreach ($row as $cell) {
                    $ch = $thickness <= 0 ? 0.0 : $cell['area'] / $thickness;
                    $out[] = new TreeCell($cell['id'], $cell['value'], $x, $cy, $thickness, $ch);
                    $cy += $ch;
                }

                $x += $thickness;
                $w -= $thickness;
            }

            if ($w <= 0 || $h <= 0) {
                // Rounding can use up the space a hair early.
                break;
            }
        }

        return $out;
    }

    /**
     * The worst aspect ratio in a row laid across $side.
     *
     * @param  list<array{id: string, value: float, area: float}>  $row
     */
    private static function worst(array $row, float $sum, float $side): float
    {
        if ($row === [] || $sum <= 0 || $side <= 0) {
            return INF;
        }

        $areas = array_column($row, 'area');
        $min = min($areas);
        $max = max($areas);
        $s2 = $sum * $sum;
        $side2 = $side * $side;

        return max(($side2 * $max) / $s2, $s2 / ($side2 * $min));
    }
}
