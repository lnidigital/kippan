<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

class AuthController extends Controller
{
    /**
     * Register a new user and issue an API token for the device.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = User::create($request->safe()->only(['name', 'email', 'password']));

        event(new Registered($user));

        return $this->tokenResponse($user, $request->string('device_name')->toString(), Response::HTTP_CREATED);
    }

    /**
     * Exchange credentials for an API token for the device.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->string('email')->toString())->first();

        if (! $user || ! Hash::check($request->string('password')->toString(), $user->password)) {
            throw ValidationException::withMessages([
                'email' => [__('auth.failed')],
            ]);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $this->checkTwoFactor($user, $request);
        }

        return $this->tokenResponse($user, $request->string('device_name')->toString());
    }

    /**
     * Emails a link to the website's reset-password page. The answer is the
     * same whether or not the address has an account, so it cannot be used
     * to find out who uses Kippan.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'string', 'email']]);

        Password::sendResetLink(['email' => $request->string('email')->trim()->toString()]);

        return response()->json([
            'message' => __('If that address has a Kippan account, we have emailed a link to reset the password.'),
        ]);
    }

    /**
     * With 2FA on, sign-in also needs a code from the authenticator app or an
     * unused recovery code. Without one the answer says a code is needed, so
     * the app can ask for it; the password is not accepted on its own.
     */
    private function checkTwoFactor(User $user, Request $request): void
    {
        $code = trim($request->string('code')->toString());
        $recovery = trim($request->string('recovery_code')->toString());

        if ($code === '' && $recovery === '') {
            throw ValidationException::withMessages(['code' => [__('Enter the code from your authenticator app.')]])
                ->status(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($code !== '') {
            if (app(TwoFactorAuthenticationProvider::class)->verify(decrypt((string) $user->two_factor_secret), $code)) {
                return;
            }

            throw ValidationException::withMessages(['code' => [__('That code is not right. Try the latest one.')]]);
        }

        if (in_array($recovery, $user->recoveryCodes(), true)) {
            $user->replaceRecoveryCode($recovery);

            return;
        }

        throw ValidationException::withMessages(['recovery_code' => [__('That recovery code is not right, or was used already.')]]);
    }

    /**
     * Revoke the token used for the current request.
     */
    /**
     * Delete the signed-in person's account, after they confirm their
     * password: their own organizations and everything in them go with it,
     * and a shared one passes to the member who joined first (see User).
     */
    public function destroy(Request $request): Response
    {
        $request->validate(['password' => ['required', 'string']]);

        /** @var User $user */
        $user = $request->user();

        if (! Hash::check((string) $request->input('password'), $user->password)) {
            throw ValidationException::withMessages(['password' => __('The password is incorrect.')]);
        }

        $user->tokens()->delete();
        $user->delete();

        return response()->noContent();
    }

    public function logout(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $user->currentAccessToken()->delete();

        return response()->noContent();
    }

    /**
     * Get the authenticated user.
     */
    public function user(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    private function tokenResponse(User $user, string $deviceName, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json([
            'token' => $user->createToken($deviceName)->plainTextToken,
            'user' => new UserResource($user),
        ], $status);
    }
}
