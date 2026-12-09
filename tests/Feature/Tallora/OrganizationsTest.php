<?php

namespace Tests\Feature\Tallora;

use App\Models\Organization;
use App\Models\User;
use App\Notifications\OrganizationInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class OrganizationsTest extends TestCase
{
    use RefreshDatabase;

    private function entry(User $user, string $id, string $note): void
    {
        $account = $user->accounts()->firstOrCreate(['client_id' => 'acc-x'], ['name' => 'X', 'kind' => 'checking', 'opening_cents' => 0]);
        $user->transactions()->create(['client_id' => $id, 'date' => '2026-12-01', 'account_id' => $account->id, 'amount_cents' => -500, 'kind' => 'expense', 'note' => $note]);
    }

    public function test_every_user_starts_with_a_personal_organization_they_own(): void
    {
        $user = User::factory()->create();

        $this->assertSame('Personal', $user->organization()->name);
        $this->assertTrue($user->organization()->isOwnedBy($user));
        $this->assertSame(1, $user->organizations()->count());
    }

    public function test_each_organization_has_its_own_ledger_and_switching_changes_what_is_shown(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->entry($user, 'txn-personal', 'Personal coffee');

        Livewire::test('pages::settings.organizations')->set('newName', 'Household')->call('create')->assertHasNoErrors();

        $household = $user->refresh()->organization();
        $this->assertSame('Household', $household->name);
        // A new organization has the starter set, and nothing from the other one.
        $this->assertSame(11, $household->categories()->count());
        $this->assertSame(0, $household->transactions()->count());
        $this->get(route('activity'))->assertDontSee('Personal coffee');

        $personal = $user->organizations()->where('name', 'Personal')->sole();
        $this->post(route('organizations.switch', $personal->id))->assertRedirect(route('today'));
        $this->get(route('activity'))->assertSee('Personal coffee');

        // Not a member: no switching in.
        $theirs = User::factory()->create()->organization();
        $this->post(route('organizations.switch', $theirs->id))->assertNotFound();
    }

    public function test_an_invited_person_joins_and_shares_the_ledger(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $this->actingAs($owner);
        $this->entry($owner, 'txn-shared', 'Groceries for us');

        Livewire::test('pages::settings.organizations')->set('inviteEmail', 'Partner@Example.com')->call('invite')->assertHasNoErrors();

        $invitation = $owner->organization()->invitations()->sole();
        $this->assertSame('partner@example.com', $invitation->email);
        Notification::assertSentOnDemand(OrganizationInvitationNotification::class);

        // Someone else can't use the link.
        $this->actingAs(User::factory()->create(['email' => 'stranger@example.com']))
            ->get($invitation->url())->assertOk()->assertSee('This invitation was sent to partner@example.com');

        $partner = User::factory()->create(['email' => 'partner@example.com']);
        $this->actingAs($partner)->get($invitation->url())->assertRedirect(route('today'));

        $shared = $owner->organization();
        $this->assertSame(Organization::MEMBER, $shared->roleOf($partner));
        $this->assertSame($shared->id, $partner->refresh()->organization()->id);
        $this->get(route('activity'))->assertSee('Groceries for us');
        $this->assertModelMissing($invitation);
        $this->get($invitation->url())->assertSee('This invitation has been used or withdrawn.');
    }

    public function test_a_guest_without_an_account_signs_up_with_the_email_filled_in_and_joins(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com', 'name' => 'Owner']);
        $owner->organization()->update(['name' => 'Family']);
        $invitation = $owner->organization()->invitations()->create(['email' => 'new@example.com', 'token' => str_repeat('a', 40), 'invited_by' => $owner->id]);

        $this->get($invitation->url())->assertRedirect(route('register', ['email' => 'new@example.com']));
        $this->get(route('register', ['email' => 'new@example.com']))
            ->assertOk()
            ->assertSee('value="new@example.com"', false)
            ->assertSee('Create your account to join Family');

        // Signing up comes straight back to the invitation, which accepts it.
        $this->post(route('register.store'), [
            'name' => 'New Person', 'email' => 'new@example.com',
            'password' => 'a-Long-password-9', 'password_confirmation' => 'a-Long-password-9',
        ])->assertRedirect($invitation->url());
        $this->get($invitation->url())->assertRedirect(route('today'));

        $joined = User::where('email', 'new@example.com')->sole();
        $this->assertSame('Family', $joined->organization()->name);
        $this->assertTrue($joined->hasVerifiedEmail(), 'the emailed link proves the address');
    }

    public function test_a_guest_with_an_account_is_sent_to_log_in_with_the_email_filled_in(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        User::factory()->create(['email' => 'partner@example.com']);
        $invitation = $owner->organization()->invitations()->create(['email' => 'Partner@example.com', 'token' => str_repeat('b', 40), 'invited_by' => $owner->id]);

        $this->get($invitation->url())->assertRedirect(route('login', ['email' => 'Partner@example.com']));
        $this->get(route('login', ['email' => 'Partner@example.com']))->assertSee('value="Partner@example.com"', false)->assertSee('Log in to join');
    }

    public function test_only_the_owner_manages_the_organization_and_a_member_can_leave(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $shared = $owner->organization();
        $shared->users()->attach($member->id, ['role' => Organization::MEMBER]);
        $member->switchOrganization($shared);

        $this->actingAs($member);
        Livewire::test('pages::settings.organizations')->set('inviteEmail', 'x@example.com')->call('invite')->assertForbidden();
        Livewire::test('pages::settings.organizations')->call('removeMember', $owner->id)->assertForbidden();
        Livewire::test('pages::settings.organizations')->call('deleteOrganization')->assertForbidden();
        Livewire::test('pages::settings.organizations')->set('rename', 'Mine now')->call('saveName')->assertForbidden();

        Livewire::test('pages::settings.organizations')->call('leave')->assertRedirect(route('today'));
        $this->assertFalse($member->belongsToOrganization($shared));
        $this->assertSame('Personal', $member->refresh()->organization()->name);
        $this->assertNotSame($shared->id, $member->organization()->id);
    }

    public function test_the_owner_removes_people_and_deletes_an_organization_but_not_their_last(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $this->actingAs($owner);

        Livewire::test('pages::settings.organizations')->call('deleteOrganization');
        $this->assertSame(1, $owner->organizations()->count());

        $owner->createOrganization('Business');
        $business = $owner->organization();
        $business->users()->attach($member->id, ['role' => Organization::MEMBER]);
        $this->entry($owner, 'txn-biz', 'Invoice');

        Livewire::test('pages::settings.organizations')->call('removeMember', $member->id);
        $this->assertFalse($member->belongsToOrganization($business));

        Livewire::test('pages::settings.organizations')->call('deleteOrganization')->assertRedirect(route('today'));
        $this->assertModelMissing($business);
        $this->assertDatabaseMissing('transactions', ['client_id' => 'txn-biz']);
        $this->assertSame('Personal', $owner->refresh()->organization()->name);
    }

    public function test_the_api_works_on_the_first_organization_unless_another_is_named(): void
    {
        $user = User::factory()->create();
        $this->entry($user, 'txn-first', 'From the phone');
        $user->createOrganization('Business');   // now the one chosen on the web
        Sanctum::actingAs($user->refresh());

        $this->getJson('/api/v1/transactions')->assertOk()->assertJsonPath('data.0.id', 'txn-first');

        $business = $user->organizations()->where('name', 'Business')->sole();
        $this->getJson('/api/v1/transactions', ['X-Kippan-Organization' => (string) $business->id])->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/organizations')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.current', true);

        $other = User::factory()->create()->organization();
        $this->getJson('/api/v1/transactions', ['X-Kippan-Organization' => (string) $other->id])->assertForbidden();
    }

    public function test_a_shared_organization_outlives_its_owner(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $shared = $owner->organization();
        $shared->users()->attach($member->id, ['role' => Organization::MEMBER]);
        $alone = $owner->createOrganization('Solo');

        $owner->delete();

        $this->assertModelExists($shared);
        $this->assertTrue($shared->isOwnedBy($member));
        $this->assertModelMissing($alone);
    }

    public function test_the_no_budget_card_can_be_closed_for_good(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test('pages::ledger.today')->assertSee('No budget set yet')->call('dismissNoBudget')->assertDontSee('No budget set yet');

        $this->assertTrue($user->refresh()->hasDismissed('today.no-budget'));
        $this->get(route('today'))->assertDontSee('No budget set yet');
    }
}
