<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\RestoreBackup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Turning an entry into a transfer, and linking two entries as one, on the
 * app's sample ledger (18 Sep 2026).
 */
class WebTransferConversionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/cashflow_parity.json')), true, flags: JSON_THROW_ON_ERROR);
        $scenario = collect($fixture['scenarios'])->firstWhere('name', 'sample');

        $this->user = User::factory()->create(['period_start_day' => $scenario['periodStartDay']]);
        $this->user->forceFill(['timezone' => 'UTC'])->save();
        (new RestoreBackup)->handle($this->user, $scenario['stores']);

        $this->travelTo(now()->setDate(2026, 9, 18)->setTime(12, 0));
        $this->actingAs($this->user);
    }

    private function add(string $id, string $account, int $cents, string $note): void
    {
        $this->user->transactions()->create([
            'client_id' => $id, 'date' => '2026-09-16', 'note' => $note, 'amount_cents' => $cents,
            'kind' => $cents < 0 ? 'expense' : 'income',
            'account_id' => $this->user->accounts()->where('client_id', $account)->value('id'),
            'category_id' => $this->user->categories()->where('client_id', $cents < 0 ? 'cat-home' : 'cat-freelance')->value('id'),
        ]);
    }

    public function test_spending_becomes_a_transfer_out_of_its_account_and_keeps_its_id_and_comments(): void
    {
        $this->add('txn-imp-abc', 'acc-everyday', -50000, 'TRANSFER TO SAVINGS');
        $this->user->transactions()->where('client_id', 'txn-imp-abc')->sole()->comments()->create(['user_id' => $this->user->id, 'body' => 'monthly']);

        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-imp-abc')
            ->call('edit')
            ->set('kind', 'transfer')
            ->assertSet('accountId', 'acc-everyday')
            ->assertSee('Saving turns this entry into one side of a transfer')
            ->set('toAccountId', 'acc-savings')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('ledger-changed');

        $legs = $this->user->transactions()->where('transfer_id', '!=', null)->where('note', 'TRANSFER TO SAVINGS')->with('account')->get()->keyBy(fn ($t) => $t->account->client_id);
        $this->assertSame([-50000, 50000], [$legs['acc-everyday']->amount_cents, $legs['acc-savings']->amount_cents]);
        $this->assertSame('txn-imp-abc', $legs['acc-everyday']->client_id);
        $this->assertNull($legs['acc-everyday']->category_id);
        $this->assertSame('monthly', $legs['acc-everyday']->comments()->sole()->body);
        // Not remembered as a deleted import: it still exists, as a transfer.
        $this->assertFalse($this->user->deletedImports()->exists());
    }

    public function test_money_received_becomes_a_transfer_into_its_account(): void
    {
        $this->add('txn-in-1', 'acc-savings', 20000, 'From checking');

        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-in-1')->call('edit')
            ->set('kind', 'transfer')
            ->assertSet('toAccountId', 'acc-savings')
            ->set('accountId', 'acc-everyday')
            ->call('save')
            ->assertHasNoErrors();

        $leg = $this->user->transactions()->where('client_id', 'txn-in-1')->sole();
        $this->assertSame([20000, 'transfer'], [$leg->amount_cents, $leg->kind->value]);
        $this->assertSame(-20000, $this->user->transactions()->where('transfer_id', $leg->transfer_id)->where('client_id', '!=', 'txn-in-1')->value('amount_cents'));

        // The entry's own account has to stay on its side.
        $this->add('txn-out-2', 'acc-everyday', -1000, 'x');
        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-out-2')->call('edit')->set('kind', 'transfer')
            ->set('accountId', 'acc-cash')->set('toAccountId', 'acc-savings')
            ->call('save')
            ->assertHasErrors('accountId');
    }

    public function test_two_entries_are_linked_as_a_transfer_on_activity(): void
    {
        $this->add('txn-out', 'acc-everyday', -30000, 'CARD PAYMENT');
        $this->add('txn-in', 'acc-savings', 30000, 'PAYMENT THANK YOU');
        $this->user->transactions()->where('client_id', 'txn-in')->update(['date' => '2026-09-17']);

        Livewire::test('pages::ledger.activity')
            ->call('toggleSelecting')
            ->set('selected', ['txn-out', 'txn-in'])
            ->assertSee('Link as transfer')
            ->call('bulkLink')
            ->assertSet('selected', []);

        $legs = $this->user->transactions()->whereIn('client_id', ['txn-out', 'txn-in'])->get();
        $this->assertSame(['transfer'], $legs->pluck('kind')->map->value->unique()->values()->all());
        $this->assertCount(1, $legs->pluck('transfer_id')->unique());
        $this->assertSame([null], $legs->pluck('category_id')->unique()->values()->all());
        $this->assertSame(['2026-09-16'], $legs->map(fn ($t) => $t->date->format('Y-m-d'))->unique()->values()->all());
        // The account balances don't move: each entry stays where it was.
        $this->assertSame(['PAYMENT THANK YOU', 'CARD PAYMENT'], $legs->sortByDesc('amount_cents')->pluck('note')->values()->all());
    }

    public function test_entries_that_dont_mirror_each_other_are_not_linked(): void
    {
        $this->add('txn-a', 'acc-everyday', -30000, 'a');
        $this->add('txn-b', 'acc-savings', 29000, 'b');
        $this->add('txn-c', 'acc-everyday', 30000, 'c');

        foreach ([['txn-a', 'txn-b'], ['txn-a', 'txn-c'], ['txn-a']] as $pair) {
            Livewire::test('pages::ledger.activity')->call('toggleSelecting')->set('selected', $pair)->call('bulkLink');
        }

        $this->assertSame(0, $this->user->transactions()->whereIn('client_id', ['txn-a', 'txn-b', 'txn-c'])->whereNotNull('transfer_id')->count());
    }
}
