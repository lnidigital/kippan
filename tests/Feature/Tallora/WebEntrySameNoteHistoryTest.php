<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\RestoreBackup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WebEntrySameNoteHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function ledger(User $user): void
    {
        $txn = fn (string $id, string $date, int $cents, string $note, ?string $transfer = null) => [
            'id' => $id, 'date' => $date, 'accountId' => 'acc-a', 'amountCents' => $cents,
            'kind' => $transfer ? 'transfer' : ($cents < 0 ? 'expense' : 'income'),
            'categoryId' => $transfer ? null : 'cat-food', 'note' => $note, 'transferId' => $transfer,
        ];
        $v = RestoreBackup::SCHEMA_VERSION;

        (new RestoreBackup)->handle($user, [
            'accounts' => ['v' => $v, 'items' => [['id' => 'acc-a', 'name' => 'Card', 'kind' => 'card', 'openingCents' => 0]]],
            'categories' => ['v' => $v, 'items' => [['id' => 'cat-food', 'name' => 'Eating out', 'hueIndex' => 1, 'isIncome' => false]]],
            'envelopes' => ['v' => $v, 'items' => []],
            'bills' => ['v' => $v, 'items' => []],
            'transactions' => ['v' => $v, 'items' => [
                $txn('txn-now', '2026-12-05', -650, 'Starbucks'),
                $txn('txn-old1', '2026-12-01', -575, 'starbucks '),
                $txn('txn-old2', '2026-11-20', -495, 'Starbucks'),
                $txn('txn-later', '2026-12-06', -700, 'Starbucks'),
                $txn('txn-other', '2026-11-30', -1200, 'Chipotle'),
                $txn('xfer-1a', '2026-11-29', -500, 'Starbucks', 'xfer-1'),
            ]],
        ]);
    }

    public function test_details_list_earlier_entries_with_the_same_note(): void
    {
        $user = User::factory()->create(['timezone' => 'UTC']);
        $this->ledger($user);

        $form = Livewire::actingAs($user)->test('ledger.entry-form')->call('open', 'txn-now');

        $this->assertSame(['txn-old1', 'txn-old2'], array_map(fn ($t) => $t->id, $form->instance()->earlierSameNote()));
        $form->assertSee('Earlier “Starbucks”')->assertSee('2 entries, averaging $5.35');

        // Opening one of them from the list shows that entry.
        $form->call('open', 'txn-old2')->assertSet('editingId', 'txn-old2');
        $this->assertSame([], $form->instance()->earlierSameNote());
        $form->assertDontSee('Earlier “Starbucks”');
    }

    public function test_no_list_without_a_note(): void
    {
        $user = User::factory()->create(['timezone' => 'UTC']);
        $this->ledger($user);

        Livewire::actingAs($user)->test('ledger.entry-form')->call('open', 'txn-other')
            ->assertDontSee('Earlier “');
    }
}
