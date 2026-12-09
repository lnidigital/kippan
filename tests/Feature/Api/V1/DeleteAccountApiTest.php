<?php

namespace Tests\Feature\Api\V1;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeleteAccountApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_can_delete_the_account_after_the_password_is_confirmed(): void
    {
        $user = User::factory()->create();
        $personal = $user->organization();
        $token = $user->createToken('phone')->plainTextToken;

        $this->withToken($token)->deleteJson('/api/v1/user', ['password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertModelExists($user);

        $this->withToken($token)->deleteJson('/api/v1/user', ['password' => 'password'])->assertNoContent();

        $this->assertModelMissing($user);
        $this->assertModelMissing($personal);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_a_shared_organization_passes_to_the_next_member(): void
    {
        $owner = User::factory()->create();
        $shared = $owner->organization();
        $partner = User::factory()->create();
        $shared->users()->attach($partner->id, ['role' => Organization::MEMBER]);

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/v1/user', ['password' => 'password'])->assertNoContent();

        $this->assertModelExists($shared);
        $this->assertTrue($shared->fresh()->isOwnedBy($partner));
    }
}
