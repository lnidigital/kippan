<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Tallora\UpsertTransaction;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Rules live with the write, so the API and the web forms validate alike.
 */
class UpsertTransactionRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $user = $this->user();

        return UpsertTransaction::rules($user instanceof User ? $user : null);
    }
}
