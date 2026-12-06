<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ValidatesOwnedRecords;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpsertEnvelopeRequest extends FormRequest
{
    use ValidatesOwnedRecords;

    /**
     * @return array<string, array<int, ValidationRule|string|object>>
     */
    public function rules(): array
    {
        return [
            'categoryId' => ['required', 'string', $this->owned('categories')],
            'budgetCents' => ['required', 'integer', 'between:0,'.self::MAX_CENTS],
            'rollover' => ['sometimes', 'boolean'],
        ];
    }
}
