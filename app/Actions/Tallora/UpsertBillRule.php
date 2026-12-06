<?php

namespace App\Actions\Tallora;

use App\Enums\Cadence;
use App\Models\BillRule;
use App\Models\User;
use App\Tallora\LedgerRules;
use Illuminate\Validation\Rule;

/**
 * Creates or replaces the recurring rule with this app id.
 */
class UpsertBillRule
{
    /**
     * @param  array<string, mixed>  $input  The raw input: the anchor day's range depends on its cadence.
     * @return array<string, array<int, mixed>>
     */
    public static function rules(?User $user, array $input): array
    {
        $weekly = ($input['cadence'] ?? null) === Cadence::Weekly->value;

        return [
            'name' => ['required', 'string', 'max:255'],
            'amountCents' => LedgerRules::cents(),
            'accountId' => ['required', 'string', LedgerRules::owned($user, 'accounts')],
            'categoryId' => ['nullable', 'string', LedgerRules::owned($user, 'categories')],
            'cadence' => ['required', Rule::enum(Cadence::class)],
            // Weekday 1–7 for weekly rules, day of month 1–31 otherwise.
            'anchorDay' => ['required', 'integer', $weekly ? 'between:1,7' : 'between:1,31'],
            'anchorMonth' => ['sometimes', 'integer', 'between:1,12'],
            'startsOn' => ['required', 'date_format:Y-m-d'],
            'endsOn' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:startsOn'],
            'paused' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  Validated against {@see rules()}.
     */
    public function handle(User $user, string $clientId, array $input): BillRule
    {
        $rule = $user->billRules()->firstOrNew(['client_id' => $clientId]);

        $rule->fill([
            'name' => $input['name'],
            'amount_cents' => $input['amountCents'],
            'account_id' => Lookup::account($user, $input['accountId']),
            'category_id' => Lookup::category($user, $input['categoryId'] ?? null),
            'cadence' => $input['cadence'],
            'anchor_day' => $input['anchorDay'],
            'anchor_month' => $input['anchorMonth'] ?? 1,
            'starts_on' => $input['startsOn'],
            'ends_on' => $input['endsOn'] ?? null,
            'paused' => (bool) ($input['paused'] ?? false),
        ])->save();

        return $rule->load('account:id,client_id', 'category:id,client_id');
    }
}
