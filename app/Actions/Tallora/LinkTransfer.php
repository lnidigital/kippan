<?php

namespace App\Actions\Tallora;

use App\Enums\TransactionKind;
use App\Models\User;
use App\Tallora\ClientId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Joins two entries that are the two sides of one movement of money (a card
 * payment out of checking, and the same payment into the card) into a
 * transfer, so neither counts as spending or income.
 *
 * Both entries keep their ids, notes and comments. They take the date the
 * money left, and lose their categories.
 */
class LinkTransfer
{
    /**
     * @return string The new transfer's id.
     */
    public function handle(User $user, string $firstId, string $secondId): string
    {
        $entries = $user->transactions()->whereIn('client_id', [$firstId, $secondId])->get();

        if ($firstId === $secondId || $entries->count() !== 2) {
            $this->fail(__('Choose two entries.'));
        }

        if ($entries->contains(fn ($t) => $t->transfer_id !== null)) {
            $this->fail(__('One of them is already a transfer.'));
        }

        if ($entries[0]->account_id === $entries[1]->account_id) {
            $this->fail(__('The two entries have to be on different accounts.'));
        }

        $out = $entries->first(fn ($t) => $t->amount_cents < 0);
        $in = $entries->first(fn ($t) => $t->amount_cents > 0);

        if ($out === null || $in === null || $out->amount_cents !== -$in->amount_cents) {
            $this->fail(__('One has to be money out and the other the same amount in.'));
        }

        $transferId = ClientId::next('xfer');

        DB::transaction(function () use ($out, $in, $transferId) {
            foreach ([$out, $in] as $t) {
                $t->forceFill([
                    'kind' => TransactionKind::Transfer,
                    'category_id' => null,
                    'transfer_id' => $transferId,
                    'date' => $out->date,
                ])->save();
            }
        });

        return $transferId;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['link' => $message]);
    }
}
