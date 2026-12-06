<?php

namespace App\Actions\Tallora;

use App\Enums\TransactionKind;
use App\Models\Transaction;
use App\Models\User;
use App\Tallora\LedgerConflict;
use App\Tallora\LedgerRules;
use Illuminate\Validation\Rule;

/**
 * Creates or replaces the expense or income with this app id. Transfers are
 * written in pairs by {@see SaveTransfer}.
 */
class UpsertTransaction
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(?User $user): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'accountId' => ['required', 'string', LedgerRules::owned($user, 'accounts')],
            'amountCents' => LedgerRules::cents(),
            'kind' => ['required', Rule::enum(TransactionKind::class)->except([TransactionKind::Transfer])],
            'categoryId' => ['nullable', 'string', LedgerRules::owned($user, 'categories')],
            'note' => ['nullable', 'string', 'max:2000'],
            'isSample' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  Validated against {@see rules()}.
     */
    public function handle(User $user, string $clientId, array $input): Transaction
    {
        $transaction = $user->transactions()->firstOrNew(['client_id' => $clientId]);

        if ($transaction->transfer_id !== null) {
            throw new LedgerConflict('This transaction is half of a transfer. Edit it through the transfers endpoint.');
        }

        $transaction->fill([
            'date' => $input['date'],
            'account_id' => Lookup::account($user, $input['accountId']),
            'amount_cents' => $input['amountCents'],
            'kind' => $input['kind'],
            'category_id' => Lookup::category($user, $input['categoryId'] ?? null),
            'note' => $input['note'] ?? null,
            'is_sample' => (bool) ($input['isSample'] ?? false),
        ])->save();

        return $transaction->load('account:id,client_id', 'category:id,client_id');
    }
}
