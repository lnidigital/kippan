<?php

namespace App\Http\Resources;

use App\Models\BillRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shaped like the app's BillRule.toJson.
 *
 * @mixin BillRule
 */
class BillRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->client_id,
            'name' => $this->name,
            'amountCents' => $this->amount_cents,
            'accountId' => $this->account->client_id,
            'categoryId' => $this->category?->client_id,
            'cadence' => $this->cadence->value,
            'anchorDay' => $this->anchor_day,
            'anchorMonth' => $this->anchor_month,
            'startsOn' => $this->starts_on->toDateString(),
            'endsOn' => $this->ends_on?->toDateString(),
            'paused' => $this->paused,
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
