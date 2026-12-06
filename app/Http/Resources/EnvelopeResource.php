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
            ...($this->target_cents !== null ? ['targetCents' => $this->target_cents] : []),
            ...($this->target_date !== null ? ['targetDate' => $this->target_date->toDateString()] : []),
            ...($this->starts_on !== null ? ['startsOn' => $this->starts_on->toDateString()] : []),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
