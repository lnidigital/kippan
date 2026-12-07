<?php

namespace App\Actions\Tallora;

use App\Models\Organization;
use App\Models\User;

/**
 * The two ledger settings that live on the user: the currency symbol printed
 * before amounts, and the day of the month a budget period starts.
 */
class UpdateSettings
{
    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'currencySymbol' => ['sometimes', 'required', 'string', 'max:8'],
            // Limited to 28 so every month has a valid start day.
            'periodStartDay' => ['sometimes', 'required', 'integer', 'between:1,28'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  Validated against {@see rules()}.
     */
    public function handle(User $user, array $input): Organization
    {
        $organization = $user->organization();

        $organization->forceFill([
            'currency_symbol' => $input['currencySymbol'] ?? $organization->currency_symbol,
            'period_start_day' => $input['periodStartDay'] ?? $organization->period_start_day,
        ])->save();

        return $organization;
    }
}
