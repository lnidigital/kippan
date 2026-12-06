<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_can_register_and_receive_a_token(): void
    {
        $response = $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'device_name' => 'iPhone 17',
        ]);

        $response
            ->assertCreated()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email']])
            ->assertJsonPath('user.email', 'test@example.com')
            ->assertJsonMissingPath('user.password');

        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'iPhone 17']);
    }

    public function test_registration_requires_a_unique_email(): void
    {
        User::factory()->create(['email' => 'test@example.com']);

        $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'device_name' => 'iPhone 17',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_users_can_log_in_and_receive_a_token(): void
    {
        $user = User::factory()->create();

        $response = $this->postJson(route('api.v1.auth.login'), [
            'email' => $user->email,
            'password' => 'password',
            'device_name' => 'Pixel 10',
        ]);

        $response
            ->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email']])
            ->assertJsonPath('user.id', $user->id);

        $this->getJson(route('api.v1.user'), [
            'Authorization' => 'Bearer '.$response->json('token'),
        ])->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_users_can_not_log_in_with_an_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->postJson(route('api.v1.auth.login'), [
            'email' => $user->email,
            'password' => 'wrong-password',
            'device_name' => 'Pixel 10',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_requires_a_device_name(): void
    {
        $user = User::factory()->create();

        $this->postJson(route('api.v1.auth.login'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertUnprocessable()->assertJsonValidationErrors('device_name');
    }

    public function test_guests_can_not_fetch_the_user(): void
    {
        $this->getJson(route('api.v1.user'))->assertUnauthorized();
    }

    public function test_authenticated_users_can_fetch_themselves(): void
    {
        $user = Sanctum::actingAs(User::factory()->create());

        $this->getJson(route('api.v1.user'))
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.email', $user->email);
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $user = User::factory()->create();
        $phoneToken = $user->createToken('phone')->plainTextToken;
        $user->createToken('tablet');

        $this->postJson(route('api.v1.auth.logout'), [], [
            'Authorization' => 'Bearer '.$phoneToken,
        ])->assertNoContent();

        $this->assertDatabaseMissing('personal_access_tokens', ['name' => 'phone']);
        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'tablet']);
    }
}
