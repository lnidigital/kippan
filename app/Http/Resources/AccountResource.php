<?php

namespace App\Http\Resources;

use App\Models\Account;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shaped like the app's Account.toJson, so the app can read it unchanged.
 *
 * @mixin Account
 */
class AccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->client_id,
            'name' => $this->name,
            'kind' => $this->kind->value,
            'openingCents' => $this->opening_cents,
            'archived' => $this->archived,
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
