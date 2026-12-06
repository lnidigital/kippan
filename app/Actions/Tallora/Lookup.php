<?php

namespace App\Actions\Tallora;

use App\Models\User;

/**
 * Turns the app ids a write names into the user's database ids.
 */
final class Lookup
{
    public static function account(User $user, string $clientId): int
    {
        return (int) $user->accounts()->where('client_id', $clientId)->value('id');
    }

    public static function category(User $user, ?string $clientId): ?int
    {
        if ($clientId === null) {
            return null;
        }

        return (int) $user->categories()->where('client_id', $clientId)->value('id');
    }
}
