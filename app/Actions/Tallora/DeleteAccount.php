<?php

namespace App\Actions\Tallora;

use App\Models\User;
use App\Tallora\LedgerConflict;

/**
 * Deletes an account. One with transactions or bills must be archived
 * instead, or the ledger would lose where that money sat.
 */
class DeleteAccount
{
    public function handle(User $user, string $clientId): void
    {
        $account = $user->accounts()->where('client_id', $clientId)->firstOrFail();

        if ($account->transactions()->exists() || $account->billRules()->exists()) {
            throw new LedgerConflict('This account has transactions or bills. Archive it instead.');
        }

        $account->delete();
    }
}
