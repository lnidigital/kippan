<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\AccountKind;
use App\Enums\Cadence;
use App\Enums\TransactionKind;
use App\Http\Requests\Api\V1\Concerns\ValidatesOwnedRecords;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A backup file as the app's BackupService exports it. All five stores must be
 * present: restoring some and not others would leave rows pointing at records
 * that no longer exist.
 */
class RestoreBackupRequest extends FormRequest
{
    use ValidatesOwnedRecords;

    /**
     * The newest store schema version this API understands.
     */
    public const SCHEMA_VERSION = 1;

    /**
     * @return array<string, array<int, ValidationRule|string|object>>
     */
    public function rules(): array
    {
        $accountIds = $this->clientIds('accounts');
        $id = ['required', 'string', 'max:64', 'distinct'];
        $cents = $this->centsRules();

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
            'stores.categories.items.*.hueIndex' => ['required', 'integer', 'between:0,255'],
            'stores.categories.items.*.isIncome' => ['sometimes', 'boolean'],

            'stores.envelopes.items.*.id' => $id,
            'stores.envelopes.items.*.categoryId' => ['required', 'string', 'distinct'],
            'stores.envelopes.items.*.budgetCents' => ['required', 'integer', 'between:0,'.self::MAX_CENTS],
            'stores.envelopes.items.*.rollover' => ['sometimes', 'boolean'],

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
        ];
    }

    /**
     * The app ids in one store of the uploaded file.
     *
     * @return array<int, string>
     */
    private function clientIds(string $store): array
    {
        $items = $this->input("stores.$store.items");

        if (! is_array($items)) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : null, $items),
            'is_string',
        ));
    }
}
