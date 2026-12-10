<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CardPerkApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_lists_perks_with_credit_use_hides_them_from_today_and_comments(): void
    {
        $this->travelTo('2026-12-26 12:00:00');
        $user = User::factory()->create(['name' => 'Seong']);
        $partner = User::factory()->create(['name' => 'Mina']);
        $organization = $user->organization();
        $organization->users()->attach($partner->id, ['role' => 'member']);

        $card = $user->accounts()->create(['client_id' => 'acc-card', 'name' => 'Amex Gold', 'kind' => 'card', 'opening_cents' => 0]);
        $user->transactions()->create(['client_id' => 'txn-1', 'account_id' => $card->id, 'amount_cents' => -1000, 'date' => '2026-12-05', 'note' => 'Uber trip', 'kind' => 'expense']);
        $credit = $organization->cardPerks()->create(['account_client_id' => 'acc-card', 'kind' => 'credit', 'name' => 'Uber Cash', 'amount_cents' => 1500, 'cadence' => 'monthly', 'merchant' => 'Uber']);
        $organization->cardPerks()->create(['account_client_id' => 'acc-card', 'kind' => 'reward', 'name' => '4x dining', 'rate_bp' => 400]);

        Sanctum::actingAs($user);

        $list = $this->getJson('/api/v1/card-perks')->assertOk()->json('data');
        $this->assertCount(2, $list);
        $uber = collect($list)->firstWhere('name', 'Uber Cash');
        $this->assertSame('Amex Gold', $uber['card_name']);
        $this->assertSame(1000, $uber['credit']['used_cents']);
        $this->assertSame(500, $uber['credit']['left_cents']);
        $this->assertTrue($uber['credit']['ending_soon']);
        $this->assertFalse($uber['hidden_from_today']);
        $this->assertNull(collect($list)->firstWhere('name', '4x dining')['credit']);

        $this->getJson("/api/v1/card-perks/{$credit->id}")->assertOk()
            ->assertJsonPath('data.used_by.0.id', 'txn-1')->assertJsonPath('data.used_by.0.amount_cents', 1000);

        $this->putJson("/api/v1/card-perks/{$credit->id}/today", ['show' => false])->assertOk()->assertJsonPath('hidden_from_today', true);
        Sanctum::actingAs($partner);
        $this->withHeader('X-Kippan-Organization', (string) $organization->id)
            ->getJson("/api/v1/card-perks/{$credit->id}")->assertJsonPath('data.hidden_from_today', true)->assertJsonPath('data.hidden_by', 'Seong');

        $posted = $this->postJson("/api/v1/card-perks/{$credit->id}/comments", ['body' => '@Seong we never use this'])->assertCreated();
        $this->getJson("/api/v1/card-perks/{$credit->id}/comments")->assertOk()
            ->assertJsonPath('data.0.body', '@Seong we never use this')->assertJsonPath('data.0.mine', true);
        $this->assertSame(1, $user->notifications()->count());

        // Someone outside the organization sees nothing.
        $this->flushHeaders();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/card-perks/{$credit->id}")->assertNotFound();
        $this->putJson("/api/v1/card-perks/{$credit->id}/today", ['show' => true])->assertNotFound();
        $this->deleteJson('/api/v1/card-perk-comments/'.$posted->json('data.id'))->assertNoContent();
        $this->assertSame(1, $credit->comments()->count());

        Sanctum::actingAs($partner);
        $this->withHeader('X-Kippan-Organization', (string) $organization->id)
            ->deleteJson('/api/v1/card-perk-comments/'.$posted->json('data.id'))->assertNoContent();
        $this->assertSame(0, $credit->comments()->count());
    }
}
