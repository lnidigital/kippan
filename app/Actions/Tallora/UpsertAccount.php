<?php

namespace App\Actions\Tallora;

use App\Enums\AccountKind;
use App\Models\Account;
use App\Models\User;
use App\Tallora\LedgerRules;
use Illuminate\Validation\Rule;

/**
 * Creates or replaces the account with this app id.
 */
class UpsertAccount
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::enum(AccountKind::class)],
            'openingCents' => LedgerRules::cents(),
            'archived' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  Validated against {@see rules()}.
     */
    public function handle(User $user, string $clientId, array $input): Account
    {
        $account = $user->accounts()->firstOrNew(['client_id' => $clientId]);

        $account->fill([
            'name' => $input['name'],
            'kind' => $input['kind'],
            'opening_cents' => $input['openingCents'],
            'archived' => (bool) ($input['archived'] ?? false),
        ])->save();

        return $account;
    }
}
