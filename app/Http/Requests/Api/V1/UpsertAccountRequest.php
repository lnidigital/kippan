<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\AccountKind;
use App\Http\Requests\Api\V1\Concerns\ValidatesOwnedRecords;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertAccountRequest extends FormRequest
{
    use ValidatesOwnedRecords;

    /**
     * @return array<string, array<int, ValidationRule|string|object>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::enum(AccountKind::class)],
            'openingCents' => $this->centsRules(),
            'archived' => ['sometimes', 'boolean'],
        ];
    }
}
