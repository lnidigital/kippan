<?php

namespace App\Actions\Tallora;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Replaces everything a user has stored with the contents of an app backup.
 *
 * Mirrors the app's own import: every store is replaced together, or nothing is.
 * A category id the file no longer holds (the app keeps entries of a deleted
 * category in place) becomes uncategorized, and an envelope for such a
 * category is dropped.
 */
class RestoreBackup
{
    /**
     * @param  array<string, array{v: int, items: array<int, array<string, mixed>>}>  $stores
     * @return array<string, int> The number of rows restored per store.
     */
    public function handle(User $user, array $stores): array
    {
        return DB::transaction(function () use ($user, $stores) {
            // Children first, so no foreign key is left pointing at a deleted row.
            $user->transactions()->delete();
            $user->billRules()->delete();
            $user->envelopes()->delete();
            $user->categories()->delete();
            $user->accounts()->delete();

            $now = Carbon::now();
            $row = fn (array $values) => $values + ['user_id' => $user->id, 'created_at' => $now, 'updated_at' => $now];

            $this->insert('accounts', array_map(fn (array $item) => $row([
                'client_id' => $item['id'],
                'name' => $item['name'] ?? '',
                'kind' => $item['kind'],
                'opening_cents' => $item['openingCents'],
                'archived' => $item['archived'] ?? false,
            ]), $stores['accounts']['items']));

            $this->insert('categories', array_map(fn (array $item) => $row([
                'client_id' => $item['id'],
                'name' => $item['name'] ?? '',
                'hue_index' => $item['hueIndex'],
                'is_income' => $item['isIncome'] ?? false,
            ]), $stores['categories']['items']));

            /** @var array<string, int> $accounts */
            $accounts = $user->accounts()->pluck('id', 'client_id')->all();
            /** @var array<string, int> $categories */
            $categories = $user->categories()->pluck('id', 'client_id')->all();
            $category = fn (array $item): ?int => $categories[$item['categoryId'] ?? ''] ?? null;

            $envelopes = array_filter(
                $stores['envelopes']['items'],
                fn (array $item) => $category($item) !== null,
            );

            $this->insert('envelopes', array_map(fn (array $item) => $row([
                'client_id' => $item['id'],
                'category_id' => $category($item),
                'budget_cents' => $item['budgetCents'],
                'rollover' => $item['rollover'] ?? false,
            ]), $envelopes));

            $this->insert('bill_rules', array_map(fn (array $item) => $row([
                'client_id' => $item['id'],
                'name' => $item['name'] ?? '',
                'amount_cents' => $item['amountCents'],
                'account_id' => $accounts[$item['accountId']],
                'category_id' => $category($item),
                'cadence' => $item['cadence'],
                'anchor_day' => $item['anchorDay'],
                'anchor_month' => $item['anchorMonth'] ?? 1,
                'starts_on' => $item['startsOn'],
                'ends_on' => $item['endsOn'] ?? null,
                'paused' => $item['paused'] ?? false,
            ]), $stores['bills']['items']));

            $this->insert('transactions', array_map(fn (array $item) => $row([
                'client_id' => $item['id'],
                'date' => $item['date'],
                'account_id' => $accounts[$item['accountId']],
                'amount_cents' => $item['amountCents'],
                'kind' => $item['kind'],
                'category_id' => $item['kind'] === 'transfer' ? null : $category($item),
                'note' => $item['note'] ?? null,
                'transfer_id' => $item['transferId'] ?? null,
                'is_sample' => $item['isSample'] ?? false,
            ]), $stores['transactions']['items']));

            return [
                'accounts' => count($stores['accounts']['items']),
                'categories' => count($stores['categories']['items']),
                'envelopes' => count($envelopes),
                'bills' => count($stores['bills']['items']),
                'transactions' => count($stores['transactions']['items']),
            ];
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }
}
