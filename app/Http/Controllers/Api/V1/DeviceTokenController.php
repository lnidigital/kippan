<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class DeviceTokenController extends Controller
{
    /**
     * Registers this phone for push. A token belongs to one phone, so
     * registering it again (someone else signed in on it) moves it to
     * whoever is signed in now. The app registers on every launch.
     */
    public function store(Request $request): Response
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'platform' => ['required', Rule::in(['android', 'ios'])],
        ]);

        /** @var User $user */
        $user = $request->user();

        $token = DeviceToken::query()->firstOrNew(['device_token' => $data['token']]);
        $token->forceFill(['user_id' => $user->id, 'platform' => $data['platform']]);
        $token->exists && ! $token->isDirty() ? $token->touch() : $token->save();

        return response()->noContent($token->wasRecentlyCreated ? 201 : 204);
    }

    /** Stops pushes to this phone, before signing out. */
    public function destroy(Request $request, string $token): Response
    {
        /** @var User $user */
        $user = $request->user();
        $user->deviceTokens()->where('device_token', $token)->delete();

        return response()->noContent();
    }
}
