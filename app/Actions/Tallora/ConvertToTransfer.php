<?php

namespace App\Actions\Tallora;

use App\Enums\TransactionKind;
use App\Models\User;
use App\Tallora\ClientId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns one spending or income entry into a transfer, by adding the other
 * half on a second account.
 *
 * The entry becomes its own side of the transfer, keeping its id (so a bank
 * import still recognises it) and its comments. Its category goes: transfers
 * have none.
 */
class ConvertToTransfer
{
    /**
     * @param  array{date: string, fromAccountId: string, toAccountId: string, amountCents: int, note?: ?string}  $input  Already checked against {@see SaveTransfer::rules()}.
     * @return string The new transfer's id.
     */
    public function handle(User $user, string $clientId, array $input): string
    {
        $entry = $user->transactions()->where('client_id', $clientId)->with('account:id,client_id')->firstOrFail();

        if ($entry->transfer_id !== null) {
            throw ValidationException::withMessages(['kind' => __('This is already a transfer.')]);
        }

        // Spending left this account; money received arrived in it.
        $wasOut = $entry->amount_cents < 0;
        $side = $wasOut ? $input['fromAccountId'] : $input['toAccountId'];

        if ($side !== $entry->account->client_id) {
            throw ValidationException::withMessages([
                $wasOut ? 'fromAccountId' : 'toAccountId' => __('The money :way :account, where this entry is.', [
                    'way' => $wasOut ? __('has to leave') : __('has to arrive in'),
                    'account' => $entry->account->getAttribute('name'),
                ]),
            ]);
        }

        $transferId = ClientId::next('xfer');
        $cents = (int) $input['amountCents'];

        DB::transaction(function () use ($user, $entry, $input, $wasOut, $transferId, $cents) {
            // The entry becomes its own side in place, so its id and comments stay.
            $entry->forceFill([
                'date' => $input['date'],
                'amount_cents' => $wasOut ? -$cents : $cents,
                'kind' => TransactionKind::Transfer,
                'category_id' => null,
                'note' => $input['note'] ?? null,
                'transfer_id' => $transferId,
            ])->save();

            $user->transactions()->create([
                'client_id' => ClientId::next('txn'),
                'date' => $input['date'],
                'account_id' => Lookup::account($user, $wasOut ? $input['toAccountId'] : $input['fromAccountId']),
                'amount_cents' => $wasOut ? $cents : -$cents,
                'kind' => TransactionKind::Transfer,
                'note' => $input['note'] ?? null,
                'transfer_id' => $transferId,
            ]);
        });

        return $transferId;
    }
}
