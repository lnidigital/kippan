<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Models\User;
use App\Notifications\Channels\PushChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification as FirebaseNotification;
use Kreait\Firebase\Messaging\SendReport;
use Throwable;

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

    /**
     * Sends a test push to the signed-in person's phones straight away, and
     * says what went wrong when it cannot: Firebase not set up on the
     * server, no phone registered, or Firebase refusing.
     */
    public function test(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! PushChannel::configured()) {
            return response()->json(['message' => __('Push is not set up on the server yet: FIREBASE_CREDENTIALS is empty.')], 422);
        }

        $tokens = $user->routeNotificationForFcm();
        if ($tokens === []) {
            return response()->json(['message' => __('No phone is registered for your account yet. Open the app, allow notifications, and try again.')], 422);
        }

        $message = CloudMessage::new()
            ->withNotification(FirebaseNotification::create(__('Kippan test'), __('Push notifications work on this phone.')))
            ->withData(['kind' => 'test']);

        try {
            // Made here, so credentials that do not work are reported, not a crash.
            $report = app(Messaging::class)->sendMulticast($message, $tokens);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => __('Firebase refused the test: :error', ['error' => $e->getMessage()])], 422);
        }

        // Phones Firebase no longer knows are forgotten, like after a real push.
        $gone = [...$report->unknownTokens(), ...$report->invalidTokens()];
        DeviceToken::query()->whereIn('device_token', $gone)->delete();

        $errors = array_values(array_filter($report->failures()->map(fn (SendReport $r): ?string => $r->error()?->getMessage())));

        return response()->json([
            'sent' => $report->successes()->count(),
            'failed' => $report->failures()->count(),
            'errors' => $errors,
        ]);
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
