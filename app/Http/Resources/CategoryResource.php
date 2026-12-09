<?php

namespace App\Http\Resources;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shaped like the app's Category.toJson.
 *
 * @mixin Category
 */
class CategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->client_id,
            'name' => $this->name,
            'description' => $this->description,
            'hueIndex' => $this->hue_index,
            'isIncome' => $this->is_income,
            'hidden' => $this->hidden,
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
