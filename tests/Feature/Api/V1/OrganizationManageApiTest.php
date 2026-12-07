<?php

namespace Tests\Feature\Api\V1;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class OrganizationManageApiTest extends TestCase
{
    use RefreshDatabase;

    private function shared(): array
    {
        $owner = User::factory()->create(['name' => 'Seong']);
        $jane = User::factory()->create(['name' => 'Jane']);
        $org = $owner->organization();
        $org->users()->attach($jane->id, ['role' => Organization::MEMBER]);

        return [$owner, $jane, $org];
    }

    public function test_owner_sees_people_and_renames(): void
    {
        [$owner, , $org] = $this->shared();
        Sanctum::actingAs($owner);

        $this->getJson("/api/v1/organizations/{$org->id}")
            ->assertOk()
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonCount(2, 'data.members')
            ->assertJsonPath('data.members.0.me', true)
            ->assertJsonPath('data.members.1.name', 'Jane');

        $this->patchJson("/api/v1/organizations/{$org->id}", ['name' => 'Family'])
            ->assertOk()->assertJsonPath('data.name', 'Family');
    }

    public function test_member_cannot_manage_but_can_leave(): void
    {
        [, $jane, $org] = $this->shared();
        Sanctum::actingAs($jane);

        $this->getJson("/api/v1/organizations/{$org->id}")->assertOk()
            ->assertJsonPath('data.role', 'member')->assertJsonCount(0, 'data.invitations');
        $this->patchJson("/api/v1/organizations/{$org->id}", ['name' => 'Mine'])->assertForbidden();
        $this->postJson("/api/v1/organizations/{$org->id}/invitations", ['email' => 'x@example.com'])->assertForbidden();

        $this->deleteJson("/api/v1/organizations/{$org->id}/members/{$jane->id}")->assertNoContent();
        $this->assertFalse($jane->belongsToOrganization($org));
    }

    public function test_invite_returns_a_link_and_can_be_withdrawn(): void
    {
        Notification::fake();
        [$owner, , $org] = $this->shared();
        Sanctum::actingAs($owner);

        $res = $this->postJson("/api/v1/organizations/{$org->id}/invitations", ['email' => 'mom@example.com'])
            ->assertCreated()->assertJsonPath('data.email', 'mom@example.com');
        $this->assertStringContainsString('/invitations/', $res->json('data.url'));

        $this->deleteJson("/api/v1/organizations/{$org->id}/invitations/".$res->json('data.id'))->assertNoContent();
        $this->assertSame(0, $org->invitations()->count());
    }

    public function test_owner_removes_a_member(): void
    {
        [$owner, $jane, $org] = $this->shared();
        Sanctum::actingAs($owner);

        $this->deleteJson("/api/v1/organizations/{$org->id}/members/{$jane->id}")->assertNoContent();
        $this->assertFalse($jane->belongsToOrganization($org));
    }

    public function test_owner_cannot_leave_without_handing_over(): void
    {
        [$owner, , $org] = $this->shared();
        Sanctum::actingAs($owner);

        $this->deleteJson("/api/v1/organizations/{$org->id}/members/{$owner->id}")->assertUnprocessable();
        $this->assertTrue($org->isOwnedBy($owner));
    }

    public function test_transfer_ownership_swaps_roles(): void
    {
        [$owner, $jane, $org] = $this->shared();
        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/organizations/{$org->id}/owner", ['user_id' => $jane->id])
            ->assertOk()->assertJsonPath('data.role', 'member');

        $this->assertTrue($org->isOwnedBy($jane));
        $this->assertSame(Organization::MEMBER, $org->roleOf($owner));
        $this->assertSame(1, $org->users()->wherePivot('role', Organization::OWNER)->count());

        // The old owner can now leave.
        $this->deleteJson("/api/v1/organizations/{$org->id}/members/{$owner->id}")->assertNoContent();
    }

    public function test_transfer_to_an_outsider_is_refused(): void
    {
        [$owner, , $org] = $this->shared();
        $stranger = User::factory()->create();
        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/organizations/{$org->id}/owner", ['user_id' => $stranger->id])->assertUnprocessable();
        $this->assertTrue($org->isOwnedBy($owner));
    }

    public function test_delete_needs_another_organization_and_outsiders_get_404(): void
    {
        [$owner, , $org] = $this->shared();
        Sanctum::actingAs($owner);

        $this->deleteJson("/api/v1/organizations/{$org->id}")->assertUnprocessable();

        $other = $owner->createOrganization('Business', remember: false);
        $this->deleteJson("/api/v1/organizations/{$other->id}")->assertNoContent();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/organizations/{$org->id}")->assertNotFound();
    }

    public function test_web_make_owner(): void
    {
        [$owner, $jane, $org] = $this->shared();

        Livewire::actingAs($owner)->test('pages::settings.organizations')
            ->call('makeOwner', $jane->id)->assertHasNoErrors();

        $this->assertTrue($org->isOwnedBy($jane));
    }
}
