<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Tallora\UpdateSettings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Rules live with the write, so the API and the web forms validate alike.
 */
class UpdateSettingsRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return UpdateSettings::rules();
    }
}
