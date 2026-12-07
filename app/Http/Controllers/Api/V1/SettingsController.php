<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\UpdateSettings;
use App\Http\Requests\Api\V1\UpdateSettingsRequest;
use App\Http\Resources\SettingsResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingsController extends ApiController
{
    public function show(Request $request): SettingsResource
    {
        return new SettingsResource($this->user($request)->organization());
    }

    public function update(UpdateSettingsRequest $request, UpdateSettings $update): JsonResponse
    {
        // Always 200: the settings were changed, never created.
        return (new SettingsResource($update->handle($this->user($request), $request->validated())))->response()->setStatusCode(200);
    }
}
