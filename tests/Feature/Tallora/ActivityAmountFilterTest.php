<?php

namespace Tests\Feature\Tallora;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ActivityAmountFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_activity_filters_by_the_size_of_the_amount(): void
    {
        $this->travelTo('2026-12-08 12:00:00');
        $user = User::factory()->create();
        $account = $user->accounts()->create(['client_id' => 'acc-1', 'name' => 'Checking', 'kind' => 'checking', 'opening_cents' => 0]);
        foreach ([['Coffee', -450, 'expense'], ['Groceries run', -8999, 'expense'], ['Refund', 2500, 'income'], ['New laptop', -129900, 'expense']] as $i => [$note, $cents, $kind]) {
            $user->transactions()->create(['client_id' => "txn-$i", 'date' => '2026-12-0'.($i + 1), 'account_id' => $account->id,
                'amount_cents' => $cents, 'kind' => $kind, 'note' => $note]);
        }
        $this->actingAs($user);

        Livewire::test('pages::ledger.activity')
            ->set('minAmount', '20')
            ->assertSee('Groceries run')->assertSee('Refund')->assertSee('New laptop')->assertDontSee('Coffee')
            ->set('maxAmount', '$1,000')
            ->assertSee('Groceries run')->assertSee('Refund')->assertDontSee('New laptop')
            ->set('minAmount', '89.99')
            ->assertSee('Groceries run')->assertDontSee('Refund')
            ->set('minAmount', 'abc')
            ->assertSee('Coffee')->assertDontSee('New laptop')
            ->call('clearNarrowing')
            ->assertSet('maxAmount', '')->assertSee('New laptop');
    }
}
