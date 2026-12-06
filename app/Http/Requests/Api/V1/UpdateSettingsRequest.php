<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSettingsRequest extends FormRequest
{
    /**
     * @return array<string, array<int, ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            'currencySymbol' => ['sometimes', 'required', 'string', 'max:8'],
            // Limited to 28 so every month has a valid start day.
            'periodStartDay' => ['sometimes', 'required', 'integer', 'between:1,28'],
        ];
    }
}
