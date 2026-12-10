<?php

namespace Tests\Feature\Tallora;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PerkTodayHiddenTest extends TestCase
{
    use RefreshDatabase;

    public function test_not_interested_hides_a_credit_from_today_for_the_whole_organization(): void
    {
        $owner = User::factory()->create();
        $partner = User::factory()->create();
        $organization = $owner->organization();
        $organization->users()->attach($partner->id, ['role' => 'member']);
        $partner->switchOrganization($organization);

        $owner->accounts()->create(['client_id' => 'acc-card', 'name' => 'Amex Gold', 'kind' => 'card', 'opening_cents' => 0]);
        $perk = $organization->cardPerks()->create([
            'account_client_id' => 'acc-card', 'kind' => 'credit', 'name' => 'Streaming credit',
            'amount_cents' => 1500, 'cadence' => 'monthly', 'merchant' => 'Spotify',
        ]);
        $this->travelTo(now()->endOfMonth()->setTime(12, 0));
        $this->actingAs($owner);

        Livewire::test('pages::ledger.today')->assertSee('Streaming credit')
            ->call('hidePerk', $perk->id)->assertDontSee('Streaming credit');
        $this->assertTrue($perk->refresh()->hiddenFromToday());
        $this->assertSame($owner->id, $perk->today_hidden_by);

        $this->actingAs($partner);
        Livewire::test('pages::ledger.today')->assertDontSee('Streaming credit');
        Livewire::test('pages::ledger.perks')->assertSee('Streaming credit')->assertSee('Not on Today');

        // Shown again from the perk's window.
        Livewire::test('pages::ledger.perks')->call('show', $perk->id)->call('setOnToday', true);
        $this->assertFalse($perk->refresh()->hiddenFromToday());
        Livewire::test('pages::ledger.today')->assertSee('Streaming credit');

        // Another organization's perk cannot be hidden.
        $outsider = User::factory()->create();
        $this->actingAs($outsider);
        Livewire::test('pages::ledger.today')->call('hidePerk', $perk->id);
        $this->assertFalse($perk->refresh()->hiddenFromToday());
    }
}
