<?php

namespace App\Http\Resources;

use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An organization's period and currency.
 *
 * @mixin Organization
 */
class SettingsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'currencySymbol' => $this->currency_symbol,
            'periodStartDay' => $this->period_start_day,
        ];
    }
}
