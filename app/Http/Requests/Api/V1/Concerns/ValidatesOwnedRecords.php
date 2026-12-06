<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

trait ValidatesOwnedRecords
{
    /**
     * The largest amount, in cents, the API accepts either way.
     */
    protected const MAX_CENTS = 999_999_999_999;

    /**
     * An app id that must belong to one of the authenticated user's rows in the table.
     */
    protected function owned(string $table): Exists
    {
        $user = $this->user();

        return Rule::exists($table, 'client_id')
            ->where('user_id', $user instanceof User ? $user->id : 0);
    }

    /**
     * @return array<int, string>
     */
    protected function centsRules(): array
    {
        return ['required', 'integer', 'between:-'.self::MAX_CENTS.','.self::MAX_CENTS];
    }
}
