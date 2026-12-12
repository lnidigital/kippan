<?php

namespace App\Actions\Tallora;

use App\Enums\AccountKind;
use App\Enums\Cadence;
use App\Enums\TransactionKind;
use App\Models\TransactionAttachment;
use App\Models\User;
use App\Tallora\LedgerRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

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
     * The newest store schema version this server understands.
     */
    public const SCHEMA_VERSION = 1;

    /**
     * What a backup file must hold to be restored. Every store has to be
     * there: a ledger restored without its accounts would point at nothing.
     *
     * @param  array<string, mixed>  $input  The decoded file, to read its account ids.
     * @return array<string, array<int, mixed>>
     */
    public static function rules(array $input): array
    {
        $accountIds = self::clientIds($input, 'accounts');
        $id = ['required', 'string', 'max:64', 'distinct'];
        $cents = LedgerRules::cents();

        $rules = [
            'kind' => ['required', Rule::in(['backup'])],
            'stores' => ['required', 'array'],
        ];

        foreach (['accounts', 'categories', 'envelopes', 'bills', 'transactions'] as $store) {
            $rules["stores.$store"] = ['required', 'array'];
            $rules["stores.$store.v"] = ['required', 'integer', 'between:1,'.self::SCHEMA_VERSION];
            $rules["stores.$store.items"] = ['present', 'array'];
        }

        return $rules + [
            'stores.accounts.items.*.id' => $id,
            'stores.accounts.items.*.name' => ['present', 'nullable', 'string', 'max:255'],
            'stores.accounts.items.*.kind' => ['required', Rule::enum(AccountKind::class)],
            'stores.accounts.items.*.openingCents' => $cents,
            'stores.accounts.items.*.archived' => ['sometimes', 'boolean'],

            'stores.categories.items.*.id' => $id,
            'stores.categories.items.*.name' => ['present', 'nullable', 'string', 'max:255'],
            'stores.categories.items.*.description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'stores.categories.items.*.hueIndex' => ['required', 'integer', 'between:0,255'],
            'stores.categories.items.*.isIncome' => ['sometimes', 'boolean'],
            'stores.categories.items.*.hidden' => ['sometimes', 'boolean'],

            'stores.envelopes.items.*.id' => $id,
            'stores.envelopes.items.*.categoryId' => ['required', 'string', 'distinct'],
            'stores.envelopes.items.*.budgetCents' => ['required', 'integer', 'between:0,'.LedgerRules::MAX_CENTS],
            'stores.envelopes.items.*.rollover' => ['sometimes', 'boolean'],
            'stores.envelopes.items.*.targetCents' => ['sometimes', 'nullable', 'integer', 'between:1,'.LedgerRules::MAX_CENTS],
            'stores.envelopes.items.*.targetDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'stores.envelopes.items.*.startsOn' => ['sometimes', 'nullable', 'date_format:Y-m-d'],

            'stores.bills.items.*.id' => $id,
            'stores.bills.items.*.name' => ['present', 'nullable', 'string', 'max:255'],
            'stores.bills.items.*.amountCents' => $cents,
            'stores.bills.items.*.accountId' => ['required', 'string', Rule::in($accountIds)],
            'stores.bills.items.*.categoryId' => ['nullable', 'string'],
            'stores.bills.items.*.cadence' => ['required', Rule::enum(Cadence::class)],
            'stores.bills.items.*.anchorDay' => ['required', 'integer', 'between:1,31'],
            'stores.bills.items.*.anchorMonth' => ['sometimes', 'integer', 'between:1,12'],
            'stores.bills.items.*.startsOn' => ['required', 'date_format:Y-m-d'],
            'stores.bills.items.*.endsOn' => ['nullable', 'date_format:Y-m-d'],
            'stores.bills.items.*.paused' => ['sometimes', 'boolean'],

            'stores.transactions.items.*.id' => $id,
            'stores.transactions.items.*.date' => ['required', 'date_format:Y-m-d'],
            'stores.transactions.items.*.accountId' => ['required', 'string', Rule::in($accountIds)],
            'stores.transactions.items.*.amountCents' => $cents,
            'stores.transactions.items.*.kind' => ['required', Rule::enum(TransactionKind::class)],
            'stores.transactions.items.*.categoryId' => ['nullable', 'string'],
            'stores.transactions.items.*.note' => ['nullable', 'string', 'max:2000'],
            'stores.transactions.items.*.transferId' => ['nullable', 'string', 'max:64'],
            'stores.transactions.items.*.isSample' => ['sometimes', 'boolean'],
            'stores.transactions.items.*.bank' => ['sometimes', 'nullable', 'array'],
            'stores.transactions.items.*.bank.description' => ['nullable', 'string', 'max:2000'],
            'stores.transactions.items.*.bank.reference' => ['nullable', 'string', 'max:191'],
            'stores.transactions.items.*.bank.postedOn' => ['nullable', 'date_format:Y-m-d'],
            'stores.transactions.items.*.bank.checkNumber' => ['nullable', 'string', 'max:32'],
            'stores.transactions.items.*.bank.category' => ['nullable', 'string', 'max:120'],
            'stores.transactions.items.*.bank.type' => ['nullable', 'string', 'max:60'],
            'stores.transactions.items.*.bank.foreignAmount' => ['nullable', 'numeric'],
            'stores.transactions.items.*.bank.foreignCurrency' => ['nullable', 'string', 'max:10'],
            'stores.transactions.items.*.bank.balanceCents' => ['nullable', 'integer'],
            'stores.transactions.items.*.bank.location' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * The app ids in one store of an uploaded file.
     *
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    private static function clientIds(array $input, string $store): array
    {
        $items = data_get($input, "stores.$store.items");

        if (! is_array($items)) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : null, $items),
            'is_string',
        ));
    }

    /**
     * @param  array<string, array{v: int, items: array<int, array<string, mixed>>}>  $stores
     * @return array<string, int> The number of rows restored per store.
     */
    public function handle(User $user, array $stores): array
    {
        return DB::transaction(function () use ($user, $stores) {
            // Children first, so no foreign key is left pointing at a deleted row.
            // A backup carries no attachments, so the old ones go with the entries.
            TransactionAttachment::purge(TransactionAttachment::query()->where('organization_id', $user->organization()->id));
            $user->transactions()->delete();
            $user->billRules()->delete();
            $user->envelopes()->delete();
            $user->categories()->delete();
            $user->accounts()->delete();

            $now = Carbon::now();
            $row = fn (array $values) => $values + ['organization_id' => $user->organization()->id, 'created_at' => $now, 'updated_at' => $now];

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
                'description' => $item['description'] ?? null,
                'hue_index' => $item['hueIndex'],
                'is_income' => $item['isIncome'] ?? false,
                'hidden' => $item['hidden'] ?? false,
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
                'target_cents' => $item['targetCents'] ?? null,
                'target_date' => $item['targetDate'] ?? null,
                'starts_on' => $item['startsOn'] ?? null,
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
                'bank_description' => $item['bank']['description'] ?? null,
                'bank_reference' => $item['bank']['reference'] ?? null,
                'posted_on' => $item['bank']['postedOn'] ?? null,
                'check_number' => $item['bank']['checkNumber'] ?? null,
                'bank_category' => $item['bank']['category'] ?? null,
                'payment_type' => $item['bank']['type'] ?? null,
                'foreign_amount' => $item['bank']['foreignAmount'] ?? null,
                'foreign_currency' => $item['bank']['foreignCurrency'] ?? null,
                'balance_cents' => $item['bank']['balanceCents'] ?? null,
                'location' => $item['bank']['location'] ?? null,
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
