<?php

namespace App\Tallora\Data;

use App\Models\Account as AccountModel;
use App\Models\BillRule as BillRuleModel;
use App\Models\Category as CategoryModel;
use App\Models\Envelope as EnvelopeModel;
use App\Models\Transaction as TransactionModel;
use App\Models\User;
use App\Tallora\Day;

/**
 * Everything one user has stored, as the engine reads it.
 *
 * Built either from the database or from the stores of a backup file, which
 * is the same shape the app keeps on the phone, so the engine sees identical
 * input whichever side computes.
 */
final readonly class LedgerData
{
    /**
     * @param  list<Account>  $accounts
     * @param  list<Category>  $categories
     * @param  list<Envelope>  $envelopes
     * @param  list<BillRule>  $bills
     * @param  list<Txn>  $txns
     */
    public function __construct(
        public array $accounts = [],
        public array $categories = [],
        public array $envelopes = [],
        public array $bills = [],
        public array $txns = [],
    ) {}

    /**
     * @param  array<string, mixed>  $stores  `stores` from a backup file: each `{v, items}`.
     */
    public static function fromStores(array $stores): self
    {
        $items = function (string $store) use ($stores): array {
            $blob = $stores[$store] ?? [];

            return is_array($blob) && is_array($blob['items'] ?? null) ? $blob['items'] : [];
        };

        return new self(
            accounts: array_values(array_map(Account::fromArray(...), $items('accounts'))),
            categories: array_values(array_map(Category::fromArray(...), $items('categories'))),
            envelopes: array_values(array_map(Envelope::fromArray(...), $items('envelopes'))),
            bills: array_values(array_map(BillRule::fromArray(...), $items('bills'))),
            txns: array_values(array_map(Txn::fromArray(...), $items('transactions'))),
        );
    }

    /**
     * Everything the user has stored, in the order the backup export uses.
     */
    /**
     * The ledger without hidden categories: their entries, budgets and
     * recurring rules are left out, so no screen or total counts them.
     * The categories stay, flagged, so they can still be picked.
     */
    public function withoutHidden(): self
    {
        $hidden = [];

        foreach ($this->categories as $c) {
            if ($c->hidden) {
                $hidden[$c->id] = true;
            }
        }

        if ($hidden === []) {
            return $this;
        }

        $kept = fn (?string $categoryId) => $categoryId === null || ! isset($hidden[$categoryId]);

        return new self(
            accounts: $this->accounts,
            categories: $this->categories,
            envelopes: array_values(array_filter($this->envelopes, fn (Envelope $e) => $kept($e->categoryId))),
            bills: array_values(array_filter($this->bills, fn (BillRule $b) => $kept($b->categoryId))),
            txns: array_values(array_filter($this->txns, fn (Txn $t) => $kept($t->categoryId))),
        );
    }

    public static function forUser(User $user): self
    {
        // Each table once: the id-to-client-id maps come from the rows already loaded.
        $accountRows = $user->accounts()->orderBy('id')->get();
        $categoryRows = $user->categories()->orderBy('id')->get();
        $accountIds = $accountRows->pluck('client_id', 'id')->all();
        $categoryIds = $categoryRows->pluck('client_id', 'id')->all();

        return new self(
            accounts: array_values($accountRows->map(fn (AccountModel $a) => new Account(
                id: $a->client_id,
                name: $a->name,
                kind: $a->kind,
                openingCents: $a->opening_cents,
                archived: $a->archived,
            ))->all()),
            categories: array_values($categoryRows->map(fn (CategoryModel $c) => new Category(
                id: $c->client_id,
                name: $c->name,
                hueIndex: $c->hue_index,
                isIncome: $c->is_income,
                hidden: $c->hidden,
                description: $c->description,
            ))->all()),
            envelopes: array_values($user->envelopes()->orderBy('id')->get()->map(fn (EnvelopeModel $e) => new Envelope(
                id: $e->client_id,
                categoryId: $categoryIds[$e->category_id] ?? '',
                budgetCents: $e->budget_cents,
                rollover: $e->rollover,
                targetCents: $e->target_cents,
                targetDate: $e->target_date !== null ? Day::parse($e->target_date->toDateString()) : null,
                startsOn: $e->starts_on !== null ? Day::parse($e->starts_on->toDateString()) : null,
            ))->all()),
            bills: array_values($user->billRules()->orderBy('id')->get()->map(fn (BillRuleModel $b) => new BillRule(
                id: $b->client_id,
                name: $b->name,
                amountCents: $b->amount_cents,
                accountId: $accountIds[$b->account_id] ?? '',
                cadence: $b->cadence,
                anchorDay: $b->anchor_day,
                startsOn: Day::only($b->starts_on),
                anchorMonth: $b->anchor_month,
                categoryId: $b->category_id === null ? null : ($categoryIds[$b->category_id] ?? null),
                endsOn: $b->ends_on === null ? null : Day::only($b->ends_on),
                paused: $b->paused,
            ))->all()),
            txns: array_values($user->transactions()->orderBy('date')->orderBy('id')->get()->map(fn (TransactionModel $t) => new Txn(
                id: $t->client_id,
                date: Day::only($t->date),
                accountId: $accountIds[$t->account_id] ?? '',
                amountCents: $t->amount_cents,
                kind: $t->kind,
                categoryId: $t->category_id === null ? null : ($categoryIds[$t->category_id] ?? null),
                note: $t->note ?? '',
                transferId: $t->transfer_id,
                isSample: $t->is_sample,
            ))->all()),
        );
    }
}
