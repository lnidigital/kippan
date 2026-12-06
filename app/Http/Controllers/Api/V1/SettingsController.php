<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\UpdateSettingsRequest;
use App\Http\Resources\SettingsResource;
use Illuminate\Http\Request;

class SettingsController extends ApiController
{
    public function show(Request $request): SettingsResource
    {
        return new SettingsResource($this->user($request));
    }

    public function update(UpdateSettingsRequest $request): SettingsResource
    {
        $user = $this->user($request);

        $user->forceFill([
            'currency_symbol' => $request->validated('currencySymbol', $user->currency_symbol),
            'period_start_day' => $request->validated('periodStartDay', $user->period_start_day),
        ])->save();

        return new SettingsResource($user);
    }
}
