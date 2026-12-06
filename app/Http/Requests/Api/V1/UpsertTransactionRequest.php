<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\TransactionKind;
use App\Http\Requests\Api\V1\Concerns\ValidatesOwnedRecords;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertTransactionRequest extends FormRequest
{
    use ValidatesOwnedRecords;

    /**
     * @return array<string, array<int, ValidationRule|string|object>>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'accountId' => ['required', 'string', $this->owned('accounts')],
            'amountCents' => $this->centsRules(),
            // Transfers are written in pairs through the transfers endpoint.
            'kind' => ['required', Rule::enum(TransactionKind::class)->except([TransactionKind::Transfer])],
            'categoryId' => ['nullable', 'string', $this->owned('categories')],
            'note' => ['nullable', 'string', 'max:2000'],
            'isSample' => ['sometimes', 'boolean'],
        ];
    }
}
