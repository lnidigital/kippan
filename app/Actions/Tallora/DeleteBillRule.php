<?php

namespace App\Actions\Tallora;

use App\Models\User;

class DeleteBillRule
{
    public function handle(User $user, string $clientId): void
    {
        $user->billRules()->where('client_id', $clientId)->firstOrFail()->delete();
    }
}
