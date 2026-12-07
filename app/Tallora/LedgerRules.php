<?php

namespace App\Tallora;

use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Validation pieces shared by every ledger write, whether it arrives through
 * the API or a web form.
 */
final class LedgerRules
{
    /**
     * The largest amount, in cents, accepted either way.
     */
    public const MAX_CENTS = 999_999_999_999;

    /**
     * An app id that must belong to one of the user's rows in the table.
     */
    public static function owned(?User $user, string $table): Exists
    {
        return Rule::exists($table, 'client_id')->where('organization_id', $user?->organization()->id ?? 0);
    }

    /**
     * @return array<int, string>
     */
    public static function cents(): array
    {
        return ['required', 'integer', 'between:-'.self::MAX_CENTS.','.self::MAX_CENTS];
    }
}
