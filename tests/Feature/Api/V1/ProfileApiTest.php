<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class ProfileApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These calls are limited to 6 a minute; the tests make more.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_name_email_and_password_can_be_changed(): void
    {
        $user = User::factory()->create(['password' => 'Old-pass1!x', 'email_verified_at' => now()]);
        $taken = User::factory()->create();
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/user', ['name' => 'Seong', 'email' => $taken->email])->assertJsonValidationErrors('email');

        $this->putJson('/api/v1/user', ['name' => 'Seong B', 'email' => 'new@example.com'])
            ->assertOk()->assertJsonPath('data.name', 'Seong B')->assertJsonPath('data.email', 'new@example.com');
        $this->assertNull($user->refresh()->email_verified_at);

        $this->putJson('/api/v1/user/password', ['current_password' => 'wrong', 'password' => 'New-pass1!x', 'password_confirmation' => 'New-pass1!x'])
            ->assertJsonValidationErrors('current_password');
        $this->putJson('/api/v1/user/password', ['current_password' => 'Old-pass1!x', 'password' => 'New-pass1!x', 'password_confirmation' => 'New-pass1!x'])
            ->assertNoContent();
        $this->assertTrue(Hash::check('New-pass1!x', $user->refresh()->password));
    }

    public function test_two_factor_set_up_from_the_app_then_needed_to_sign_in(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'Pass-word1!']);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/user/two-factor', ['password' => 'wrong'])->assertJsonValidationErrors('password');
        $setup = $this->postJson('/api/v1/user/two-factor', ['password' => 'Pass-word1!'])->assertOk();
        $secret = $setup->json('secret');
        $this->assertStringStartsWith('otpauth://', $setup->json('otpauth_url'));
        $this->assertFalse($user->refresh()->hasEnabledTwoFactorAuthentication(), 'not on until confirmed');

        $this->postJson('/api/v1/user/two-factor/confirm', ['code' => '000000'])->assertJsonValidationErrors('code');
        $codes = $this->postJson('/api/v1/user/two-factor/confirm', ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertOk()->json('recovery_codes');
        $this->assertCount(8, $codes);
        $this->assertTrue($user->refresh()->hasEnabledTwoFactorAuthentication());
        $this->getJson('/api/v1/user')->assertJsonPath('data.two_factor_enabled', true);

        $login = ['email' => 'me@example.com', 'password' => 'Pass-word1!', 'device_name' => 'phone'];
        $this->postJson('/api/v1/auth/login', $login)->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/auth/login', $login + ['code' => '000000'])->assertJsonValidationErrors('code');
        // A code works once; the setup code is still the current one, so
        // stand in for the next code by forgetting that it was used.
        Cache::forget('fortify.2fa_codes.'.md5((new Google2FA)->getCurrentOtp($secret)));
        $this->postJson('/api/v1/auth/login', $login + ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertOk()->assertJsonStructure(['token']);
        $this->postJson('/api/v1/auth/login', $login + ['recovery_code' => $codes[0]])->assertOk();
        $this->postJson('/api/v1/auth/login', $login + ['recovery_code' => $codes[0]])->assertJsonValidationErrors('recovery_code');

        $this->postJson('/api/v1/user/two-factor/recovery-codes', ['password' => 'Pass-word1!'])->assertOk()->assertJsonCount(8, 'recovery_codes');
        $this->deleteJson('/api/v1/user/two-factor', ['password' => 'Pass-word1!'])->assertNoContent();
        $this->assertFalse($user->refresh()->hasEnabledTwoFactorAuthentication());
        $this->postJson('/api/v1/auth/login', $login)->assertOk();
    }

    public function test_forgot_password_emails_a_reset_link_without_saying_who_has_an_account(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'me@example.com']);

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'me@example.com'])->assertOk()->json('message');
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->json('message');

        $this->assertSame($known, $unknown);
        Notification::assertSentTo($user, ResetPassword::class);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'])->assertJsonValidationErrors('email');
    }
}
