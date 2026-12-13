<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\UpdateAvatar;
use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;

/**
 * The app's Profile and Two-factor screens: the same changes the website's
 * Profile and Security pages make, with the same rules.
 */
class ProfileController extends ApiController
{
    use PasswordValidationRules, ProfileValidationRules;

    /** A new profile photo: any common image, cropped square and shrunk on the server. */
    public function avatar(Request $request, UpdateAvatar $avatars): UserResource
    {
        $request->validate(['photo' => ['required', 'file', 'image', 'max:'.UpdateAvatar::MAX_KB]]);
        $user = $this->user($request);
        $avatars->handle($user, $request->file('photo'));

        return new UserResource($user->fresh());
    }

    public function removeAvatar(Request $request, UpdateAvatar $avatars): UserResource
    {
        $user = $this->user($request);
        $avatars->remove($user);

        return new UserResource($user->fresh());
    }

    /** Name and email. A changed email is no longer verified, as on the website. */
    public function update(Request $request): UserResource
    {
        $user = $this->user($request);
        $validated = $request->validate($this->profileRules($user->id));

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        return new UserResource($user);
    }

    public function password(Request $request): Response
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => $this->passwordRules(),
        ]);

        $this->checkPassword($user, $validated['current_password'], 'current_password');
        $user->update(['password' => $validated['password']]);

        return response()->noContent();
    }

    /**
     * Starts turning 2FA on: a new secret for an authenticator app. It is
     * only on once a code from that app is confirmed.
     */
    public function enableTwoFactor(Request $request, EnableTwoFactorAuthentication $enable): JsonResponse
    {
        $user = $this->user($request);
        $this->checkPassword($user, (string) $request->input('password'));

        if ($user->hasEnabledTwoFactorAuthentication()) {
            throw ValidationException::withMessages(['password' => __('Two-factor authentication is already on.')]);
        }

        $enable($user, force: true);
        $user->refresh();

        return response()->json([
            'secret' => decrypt((string) $user->two_factor_secret),
            'otpauth_url' => $user->twoFactorQrCodeUrl(),
        ]);
    }

    /** Confirms setup with a code from the authenticator app; returns the recovery codes. */
    public function confirmTwoFactor(Request $request, ConfirmTwoFactorAuthentication $confirm): JsonResponse
    {
        $request->validate(['code' => ['required', 'string']]);
        $user = $this->user($request);

        $confirm($user, (string) $request->input('code'));

        return response()->json(['recovery_codes' => $user->refresh()->recoveryCodes()]);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->checkPassword($user, (string) $request->input('password'));

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            throw ValidationException::withMessages(['password' => __('Two-factor authentication is off.')]);
        }

        return response()->json(['recovery_codes' => $user->recoveryCodes()]);
    }

    public function disableTwoFactor(Request $request, DisableTwoFactorAuthentication $disable): Response
    {
        $user = $this->user($request);
        $this->checkPassword($user, (string) $request->input('password'));

        $disable($user);

        return response()->noContent();
    }

    private function checkPassword(User $user, string $password, string $field = 'password'): void
    {
        if ($password === '' || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([$field => __('The password is incorrect.')]);
        }
    }
}
