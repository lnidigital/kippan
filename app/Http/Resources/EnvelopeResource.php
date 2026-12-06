<?php

namespace App\Http\Resources;

use App\Models\Envelope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shaped like the app's Envelope.toJson.
 *
 * @mixin Envelope
 */
class EnvelopeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->client_id,
            'categoryId' => $this->category->client_id,
            'budgetCents' => $this->budget_cents,
            'rollover' => $this->rollover,
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
