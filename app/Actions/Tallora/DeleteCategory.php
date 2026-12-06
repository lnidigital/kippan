<?php

namespace App\Actions\Tallora;

use App\Models\User;

/**
 * Deletes a category. Its transactions and bills become uncategorized and its
 * envelope is deleted with it (by the foreign keys).
 */
class DeleteCategory
{
    public function handle(User $user, string $clientId): void
    {
        $user->categories()->where('client_id', $clientId)->firstOrFail()->delete();
    }
}
