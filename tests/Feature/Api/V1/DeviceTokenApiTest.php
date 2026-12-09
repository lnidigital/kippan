<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeviceTokenApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_phone_registers_for_push_moves_to_whoever_signs_in_and_unregisters(): void
    {
        $seong = User::factory()->create();
        $jane = User::factory()->create();

        Sanctum::actingAs($seong);
        $this->postJson('/api/v1/device-tokens', ['token' => 'abc:123', 'platform' => 'android'])->assertCreated();
        $this->postJson('/api/v1/device-tokens', ['token' => 'abc:123', 'platform' => 'android'])->assertNoContent();
        $this->postJson('/api/v1/device-tokens', ['token' => 'x', 'platform' => 'windows'])->assertUnprocessable();
        $this->assertSame(['abc:123'], $seong->routeNotificationForFcm());

        // Jane signs in on the same phone.
        Sanctum::actingAs($jane);
        $this->postJson('/api/v1/device-tokens', ['token' => 'abc:123', 'platform' => 'android'])->assertNoContent();
        $this->assertSame([], $seong->routeNotificationForFcm());
        $this->assertSame(['abc:123'], $jane->routeNotificationForFcm());

        // Seong cannot remove Jane's; Jane can.
        Sanctum::actingAs($seong);
        $this->deleteJson('/api/v1/device-tokens/abc:123')->assertNoContent();
        $this->assertSame(['abc:123'], $jane->routeNotificationForFcm());
        Sanctum::actingAs($jane);
        $this->deleteJson('/api/v1/device-tokens/abc:123')->assertNoContent();
        $this->assertDatabaseCount('device_tokens', 0);
    }

    public function test_deleting_the_account_removes_its_phones(): void
    {
        $user = User::factory()->create();
        $user->deviceTokens()->create(['device_token' => 'gone', 'platform' => 'ios']);

        $user->delete();

        $this->assertDatabaseCount('device_tokens', 0);
    }

    public function test_the_test_push_says_why_it_cannot_be_sent(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        config(['firebase.projects.app.credentials' => null]);
        $this->postJson('/api/v1/device-tokens/test')->assertUnprocessable()->assertJsonFragment(['message' => 'Push is not set up on the server yet: FIREBASE_CREDENTIALS is empty.']);

        config(['firebase.projects.app.credentials' => '{"type":"service_account"}']);
        $this->postJson('/api/v1/device-tokens/test')->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_starts_with($m, 'No phone is registered'));
    }
}
