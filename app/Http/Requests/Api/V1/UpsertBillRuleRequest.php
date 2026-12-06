<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Cadence;
use App\Http\Requests\Api\V1\Concerns\ValidatesOwnedRecords;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertBillRuleRequest extends FormRequest
{
    use ValidatesOwnedRecords;

    /**
     * @return array<string, array<int, ValidationRule|string|object>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'amountCents' => $this->centsRules(),
            'accountId' => ['required', 'string', $this->owned('accounts')],
            'categoryId' => ['nullable', 'string', $this->owned('categories')],
            'cadence' => ['required', Rule::enum(Cadence::class)],
            // Weekday 1–7 for weekly rules, day of month 1–31 otherwise.
            'anchorDay' => ['required', 'integer', $this->input('cadence') === Cadence::Weekly->value ? 'between:1,7' : 'between:1,31'],
            'anchorMonth' => ['sometimes', 'integer', 'between:1,12'],
            'startsOn' => ['required', 'date_format:Y-m-d'],
            'endsOn' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:startsOn'],
            'paused' => ['sometimes', 'boolean'],
        ];
    }
}
