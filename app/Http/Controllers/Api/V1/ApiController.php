<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

abstract class ApiController extends Controller
{
    /**
     * The authenticated user. Every query in the API is scoped through them.
     */
    protected function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }

    /**
     * Resolve the database id of the user's account with the given app id.
     */
    protected function accountId(User $user, string $clientId): int
    {
        return (int) $user->accounts()->where('client_id', $clientId)->value('id');
    }

    /**
     * Resolve the database id of the user's category with the given app id.
     */
    protected function categoryId(User $user, ?string $clientId): ?int
    {
        if ($clientId === null) {
            return null;
        }

        return (int) $user->categories()->where('client_id', $clientId)->value('id');
    }
}
