<?php

namespace App\Tallora;

use App\Enums\AccountKind;
use App\Enums\TransactionKind;
use App\Models\User;
use App\Tallora\Data\Account;
use App\Tallora\Data\BillRule;
use App\Tallora\Data\Category;
use App\Tallora\Data\Envelope;
use App\Tallora\Data\LedgerData;
use App\Tallora\Data\Txn;
use App\Tallora\Results\BillOccurrence;
use App\Tallora\Results\EnvelopeState;
use App\Tallora\Results\GoalState;
use App\Tallora\Results\LadderSeries;
use App\Tallora\Results\SafeToSpend;
use DateTimeImmutable;

/**
 * One user's ledger as of a day: the finished answers a screen shows.
 *
 * Mirrors the app's `LedgerService`, so a web page and the phone compute the
 * same figures in the same order. "Today" is passed in rather than read from
 * a clock: it is the user's calendar day, which depends on where they are.
 */
final class Ledger
{
    private readonly CashflowEngine $engine;

    public function __construct(
        public readonly LedgerData $data,
        public readonly int $periodStartDay,
        public readonly DateTimeImmutable $today,
    ) {
        $this->engine = new CashflowEngine;
    }

    /**
     * @param  bool  $withHidden  include entries in hidden categories: for
     *                            imports, opening such an entry, and asking for one by category
     */
    public static function forUser(User $user, DateTimeImmutable $today, bool $withHidden = false): self
    {
        $organization = $user->organization();
        $day = Day::only($today);
        $memo = app(LedgerMemo::class);

        // Loaded once per request and organization; the two views of it are cheap to make.
        $data = $memo->remember('data:'.$organization->id, fn () => LedgerData::forUser($user));

        return $memo->remember(
            implode(':', ['ledger', $organization->id, $organization->period_start_day, $day->format('Y-m-d'), (int) $withHidden]),
            fn () => new self($withHidden ? $data : $data->withoutHidden(), $organization->period_start_day, $day),
        );
    }

    // ── Reference data ──────────────────────────────────────────────────────

    /**
     * Grouped by kind: cash, current, savings, card.
     *
     * @return list<Account>
     */
    public function accounts(): array
    {
        $order = array_flip(array_map(fn (AccountKind $k) => $k->value, AccountKind::cases()));
        $list = $this->data->accounts;
        usort($list, fn (Account $a, Account $b) => $order[$a->kind->value] <=> $order[$b->kind->value]);

        return $list;
    }

    /**
     * @return list<Account>
     */
    public function liveAccounts(): array
    {
        return array_values(array_filter($this->accounts(), fn (Account $a) => ! $a->archived));
    }

    public function account(?string $id): ?Account
    {
        return self::find($this->data->accounts, $id);
    }

    public function txn(?string $id): ?Txn
    {
        return self::find($this->data->txns, $id);
    }

    /**
     * By name, ignoring case.
     *
     * @return list<Category>
     */
    public function categories(): array
    {
        $list = $this->data->categories;
        usort($list, fn (Category $a, Category $b) => strcmp(mb_strtolower($a->name), mb_strtolower($b->name)));

        return $list;
    }

    public function category(?string $id): ?Category
    {
        return self::find($this->data->categories, $id);
    }

    public function categoryName(?string $id): string
    {
        return $this->category($id)->name ?? 'Uncategorized';
    }

    /**
     * In the order of their categories.
     *
     * @return list<Envelope>
     */
    public function envelopes(): array
    {
        $order = [];

        foreach ($this->categories() as $i => $category) {
            $order[$category->id] = $i;
        }

        $list = $this->data->envelopes;
        usort($list, fn (Envelope $a, Envelope $b) => ($order[$a->categoryId] ?? 99) <=> ($order[$b->categoryId] ?? 99));

        return $list;
    }

    /**
     * By name, ignoring case.
     *
     * @return list<BillRule>
     */
    public function bills(): array
    {
        $list = $this->data->bills;
        usort($list, fn (BillRule $a, BillRule $b) => strcmp(mb_strtolower($a->name), mb_strtolower($b->name)));

        return $list;
    }

    // ── Transactions ────────────────────────────────────────────────────────

    /**
     * Newest first; same-day entries by id, newest first.
     *
     * @return list<Txn>
     */
    public function txns(): array
    {
        $list = $this->data->txns;
        usort($list, fn (Txn $a, Txn $b) => ($b->date <=> $a->date) ?: strcmp($b->id, $a->id));

        return $list;
    }

    /**
     * @return list<Txn>
     */
    public function txnsIn(BudgetPeriod $period, ?string $categoryId = null): array
    {
        return array_values(array_filter(
            $this->txns(),
            fn (Txn $t) => $period->contains($t->date) && ($categoryId === null || $t->categoryId === $categoryId),
        ));
    }

    /**
     * What the user entered, leaving out sample rows. What the free plan counts.
     */
    public function ownEntryCount(): int
    {
        return count(array_filter($this->data->txns, fn (Txn $t) => ! $t->isSample));
    }

    // ── Budget period ───────────────────────────────────────────────────────

    public function period(): BudgetPeriod
    {
        return BudgetPeriod::containing($this->today, $this->periodStartDay);
    }

    public function periodFor(DateTimeImmutable $date): BudgetPeriod
    {
        return BudgetPeriod::containing($date, $this->periodStartDay);
    }

    // ── Derived answers ─────────────────────────────────────────────────────

    /**
     * Today's allowance, or null when no envelope has been set up.
     */
    public function safeToSpend(): ?SafeToSpend
    {
        return $this->engine->safeToSpend(
            today: $this->today,
            period: $this->period(),
            envelopes: $this->data->envelopes,
            bills: $this->data->bills,
            txns: $this->data->txns,
        );
    }

    /**
     * @return list<EnvelopeState>
     */
    public function envelopeStates(?BudgetPeriod $period = null): array
    {
        return array_map(
            fn (Envelope $e) => $this->engine->envelopeState($e, $period ?? $this->period(), $this->data->txns),
            array_values(array_filter($this->envelopes(), fn (Envelope $e) => ! $e->isGoal())),
        );
    }

    /**
     * The goals, as of $period.
     *
     * @return list<GoalState>
     */
    public function goalStates(?BudgetPeriod $period = null): array
    {
        return array_map(
            fn (Envelope $e) => $this->goalState($e, $period),
            array_values(array_filter($this->envelopes(), fn (Envelope $e) => $e->isGoal())),
        );
    }

    public function goalState(Envelope $envelope, ?BudgetPeriod $period = null): GoalState
    {
        return $this->engine->goalState($envelope, $period ?? $this->period(), $this->periodStartDay, $this->data->txns);
    }

    public function balanceOf(Account $account): int
    {
        return $this->engine->accountBalance($account, $this->data->txns);
    }

    public function totalBalance(): int
    {
        return $this->engine->totalBalance($this->data->accounts, $this->data->txns);
    }

    /**
     * Bills due strictly after today, soonest first.
     *
     * @return list<BillOccurrence>
     */
    public function upcoming(int $days = 30): array
    {
        return $this->engine->allOccurrences($this->data->bills, Day::plus($this->today, 1), Day::plus($this->today, $days));
    }

    /**
     * Bills that fall on today. Shown beside the allowance, which leaves them out.
     *
     * @return list<BillOccurrence>
     */
    public function dueToday(): array
    {
        return $this->engine->allOccurrences($this->data->bills, $this->today, $this->today);
    }

    public function ladder(int $days = 30): LadderSeries
    {
        return $this->engine->ladder($this->totalBalance(), $this->today, $days, $this->data->bills);
    }

    /**
     * Spending by category inside $period, largest first. Uncategorized
     * spending is keyed ''.
     *
     * @return list<array{id: string, value: float}>
     */
    public function spendByCategory(BudgetPeriod $period): array
    {
        $totals = [];

        foreach ($this->data->txns as $t) {
            if ($t->kind === TransactionKind::Expense && $period->contains($t->date)) {
                $key = $t->categoryId ?? '';
                $totals[$key] = ($totals[$key] ?? 0) + abs($t->amountCents);
            }
        }

        $out = [];

        foreach ($totals as $id => $cents) {
            if ($cents > 0) {
                $out[] = ['id' => (string) $id, 'value' => (float) $cents];
            }
        }

        usort($out, fn (array $a, array $b) => $b['value'] <=> $a['value']);

        return $out;
    }

    public function spentIn(BudgetPeriod $period): int
    {
        return $this->sumIn($period, TransactionKind::Expense);
    }

    public function earnedIn(BudgetPeriod $period): int
    {
        return $this->sumIn($period, TransactionKind::Income);
    }

    // ── Export ──────────────────────────────────────────────────────────────

    /**
     * Every entry as CSV, oldest first, with ids resolved to names. The JSON
     * backup is the lossless copy; this is the one for a spreadsheet.
     * Matches the app's `exportCsv` character for character.
     */
    public function csv(): string
    {
        $quote = fn (string $s) => '"'.str_replace('"', '""', $s).'"';
        $out = "date,account,category,type,amount,note\n";

        foreach (array_reverse($this->txns()) as $t) {
            $out .= implode(',', [
                Day::encode($t->date),
                $quote($this->account($t->accountId)->name ?? ''),
                $quote($t->kind === TransactionKind::Transfer ? '' : $this->categoryName($t->categoryId)),
                $t->kind->value,
                Format::decimal($t->amountCents),
                $quote($t->note),
            ])."\n";
        }

        return $out;
    }

    public function engine(): CashflowEngine
    {
        return $this->engine;
    }

    private function sumIn(BudgetPeriod $period, TransactionKind $kind): int
    {
        $total = 0;

        foreach ($this->data->txns as $t) {
            if ($t->kind === $kind && $period->contains($t->date)) {
                $total += $kind === TransactionKind::Expense ? abs($t->amountCents) : $t->amountCents;
            }
        }

        return $total;
    }

    /**
     * @template T of Account|Category|Txn
     *
     * @param  list<T>  $items
     * @return T|null
     */
    private static function find(array $items, ?string $id): Account|Category|Txn|null
    {
        if ($id === null) {
            return null;
        }

        foreach ($items as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }

        return null;
    }
}
