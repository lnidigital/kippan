<?php

namespace App\Actions\Tallora;

use App\Models\User;

class DeleteEnvelope
{
    public function handle(User $user, string $clientId): void
    {
        $user->envelopes()->where('client_id', $clientId)->firstOrFail()->delete();
    }
}
