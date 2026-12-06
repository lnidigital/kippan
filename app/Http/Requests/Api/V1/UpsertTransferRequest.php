<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ValidatesOwnedRecords;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpsertTransferRequest extends FormRequest
{
    use ValidatesOwnedRecords;

    /**
     * @return array<string, array<int, ValidationRule|string|object>>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'fromAccountId' => ['required', 'string', $this->owned('accounts')],
            'toAccountId' => ['required', 'string', 'different:fromAccountId', $this->owned('accounts')],
            // The magnitude moved; the halves are written as -amount and +amount.
            'amountCents' => ['required', 'integer', 'between:1,'.self::MAX_CENTS],
            'note' => ['nullable', 'string', 'max:2000'],
            // The app ids of the outgoing and incoming halves.
            'fromTransactionId' => ['required', 'string', 'max:64'],
            'toTransactionId' => ['required', 'string', 'max:64', 'different:fromTransactionId'],
        ];
    }
}
