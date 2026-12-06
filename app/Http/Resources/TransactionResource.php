<?php

namespace App\Http\Resources;

use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shaped like the app's Txn.toJson.
 *
 * @mixin Transaction
 */
class TransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->client_id,
            'date' => $this->date->toDateString(),
            'accountId' => $this->account->client_id,
            'amountCents' => $this->amount_cents,
            'kind' => $this->kind->value,
            'categoryId' => $this->category?->client_id,
            'note' => $this->note ?? '',
            'transferId' => $this->transfer_id,
            'isSample' => $this->is_sample,
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
