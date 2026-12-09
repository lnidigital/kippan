<?php

namespace Tests\Feature\Tallora;

use App\Models\BillRule;
use App\Models\User;
use App\Notifications\MentionedOnBill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class BillCommentsTest extends TestCase
{
    use RefreshDatabase;

    private function rule(User $user): BillRule
    {
        $account = $user->organization()->accounts()->create(['client_id' => 'acc-1', 'name' => 'Checking', 'kind' => 'checking', 'opening_cents' => 0]);

        return $user->organization()->billRules()->create([
            'client_id' => 'bill-1', 'name' => 'Netflix', 'amount_cents' => -1599, 'account_id' => $account->id,
            'cadence' => 'monthly', 'anchor_day' => 5, 'anchor_month' => 1, 'starts_on' => now()->subMonths(3)->toDateString(),
        ]);
    }

    public function test_comments_on_a_recurring_payment_through_the_api_and_mentions(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['name' => 'Seong Bae']);
        $partner = User::factory()->create(['name' => 'Jane Bae']);
        $owner->organization()->users()->attach($partner, ['role' => 'member']);
        $partner->switchOrganization($owner->organization());
        $rule = $this->rule($owner);

        Sanctum::actingAs($partner);
        $this->withHeader('X-Kippan-Organization', (string) $rule->organization_id)->postJson('/api/v1/bill-rules/bill-1/comments', ['body' => '@Seong did the price go up?'])
            ->assertCreated()->assertJsonPath('data.mine', true)->assertJsonPath('emailed', ['Seong Bae']);

        Notification::assertSentTo($owner, MentionedOnBill::class, function (MentionedOnBill $n) use ($owner, $rule) {
            $data = $n->toArray($owner);

            return $data['kind'] === 'bill-mention' && $data['bill_id'] === 'bill-1' && $data['organization_id'] === $rule->organization_id;
        });

        Sanctum::actingAs($owner);
        $list = $this->getJson('/api/v1/bill-rules/bill-1/comments')->assertOk()->assertJsonCount(1, 'data');
        $id = $list->json('data.0.id');
        $this->assertFalse($list->json('data.0.mine'));
        $this->deleteJson('/api/v1/bill-comments/'.$id)->assertNoContent();
        $this->assertSame(1, $rule->comments()->count(), 'only the author can delete');

        $outsider = User::factory()->create();
        Sanctum::actingAs($outsider);
        $this->flushHeaders()->getJson('/api/v1/bill-rules/bill-1/comments')->assertNotFound();
    }

    public function test_the_website_window_takes_comments_and_links_open_it(): void
    {
        $user = User::factory()->create();
        $rule = $this->rule($user);
        $this->actingAs($user);

        Livewire::test('ledger.bill-detail')
            ->call('open', 'bill-1')
            ->set('comment', 'Cancel this next month')
            ->call('addComment')
            ->assertHasNoErrors()
            ->assertSee('Cancel this next month');
        $this->assertSame(1, $rule->comments()->count());

        $this->get(route('bills.show', [$rule->organization_id, 'bill-1']))->assertRedirect(route('today', ['bill' => 'bill-1']));
        $this->get(route('today', ['bill' => 'bill-1']))->assertOk()->assertSee('open-bill', false);
    }
}
