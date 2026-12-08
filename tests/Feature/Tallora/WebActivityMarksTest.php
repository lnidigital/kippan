<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\RestoreBackup;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WebActivityMarksTest extends TestCase
{
    use RefreshDatabase;

    public function test_recurring_and_needs_a_look_entries_are_marked(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(12, 0));
        $user = User::factory()->create(['timezone' => 'UTC']);
        $v = RestoreBackup::SCHEMA_VERSION;
        $txn = fn (string $id, string $date, int $cents, string $note, string $category) => [
            'id' => $id, 'date' => $date, 'accountId' => 'acc-card', 'amountCents' => $cents,
            'kind' => 'expense', 'categoryId' => $category, 'note' => $note,
        ];

        (new RestoreBackup)->handle($user, [
            'accounts' => ['v' => $v, 'items' => [['id' => 'acc-card', 'name' => 'Card', 'kind' => 'card', 'openingCents' => 0]]],
            'categories' => ['v' => $v, 'items' => [
                ['id' => 'cat-subs', 'name' => 'Subscriptions', 'hueIndex' => 1, 'isIncome' => false],
                ['id' => 'cat-food', 'name' => 'Eating out', 'hueIndex' => 2, 'isIncome' => false],
            ]],
            'envelopes' => ['v' => $v, 'items' => []],
            'bills' => ['v' => $v, 'items' => [[
                'id' => 'bill-spotify', 'name' => 'Spotify', 'amountCents' => -1199, 'accountId' => 'acc-card', 'categoryId' => 'cat-subs',
                'cadence' => 'monthly', 'anchorDay' => 8, 'startsOn' => '2026-09-01', 'endsOn' => null, 'paused' => false,
            ]]],
            'transactions' => ['v' => $v, 'items' => [
                $txn('txn-spotify', '2026-12-08', -1199, 'Spotify', 'cat-subs'),
                $txn('txn-lunch', '2026-12-07', -1450, 'Chipotle', 'cat-food'),
                $txn('txn-coffee', '2026-12-06', -575, 'Starbucks', 'cat-food'),
            ]],
        ]);

        Transaction::where('client_id', 'txn-lunch')->update(['needs_look_by' => $user->id, 'needs_look_at' => now()]);

        $page = Livewire::actingAs($user)->test('pages::ledger.activity');
        $this->assertSame(['txn-spotify' => 'Spotify'], $page->instance()->recurring());
        $this->assertSame(['txn-lunch' => true], $page->instance()->needsLook());

        $html = $page->html();
        $this->assertSame(1, substr_count($html, 'data-test="row-mark-arrow-path"'));
        $this->assertSame(1, substr_count($html, 'data-test="row-mark-flag"'));
        $this->assertStringContainsString('Recurring: Spotify', $html);
    }
}
