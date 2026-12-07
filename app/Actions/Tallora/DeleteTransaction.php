<?php

namespace App\Actions\Tallora;

use App\Models\DeletedImport;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a transaction. Deleting half of a transfer deletes both halves
 * (see the model's deleted hook).
 */
class DeleteTransaction
{
    public function handle(User $user, string $clientId): void
    {
        $transaction = $user->transactions()->where('client_id', $clientId)->firstOrFail();

        // Half of a transfer takes its partner with it; both are remembered if they were imported.
        $ids = $transaction->transfer_id === null
            ? [$transaction->client_id]
            : $user->transactions()->where('transfer_id', $transaction->transfer_id)->pluck('client_id')->all();

        DB::transaction(function () use ($user, $transaction, $ids) {
            DeletedImport::remember($user, $ids);
            $transaction->delete();
        });
    }
}
