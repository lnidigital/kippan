<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'avatar_url' => $this->resource->apiAvatarUrl(),
            'dismissed_notices' => $this->dismissed_notices ?? [],
            'mention_emails' => $this->mention_emails ?? true,
            'email_verified_at' => $this->email_verified_at,
            'two_factor_enabled' => $this->resource->hasEnabledTwoFactorAuthentication(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
