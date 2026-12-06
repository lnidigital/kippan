<?php

namespace App\Actions\Tallora;

use App\Models\User;

/**
 * Deletes a transaction. Deleting half of a transfer deletes both halves
 * (see the model's deleted hook).
 */
class DeleteTransaction
{
    public function handle(User $user, string $clientId): void
    {
        $user->transactions()->where('client_id', $clientId)->firstOrFail()->delete();
    }
}
