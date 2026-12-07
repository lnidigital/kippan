<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\RestoreBackup;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Activity's Uncategorized filter and its bulk changes, on the app's sample
 * ledger (18 Sep 2026).
 */
class WebActivityBulkTest extends TestCase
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

    private function txn(string $clientId): Transaction
    {
        return $this->user->transactions()->where('client_id', $clientId)->with('account', 'category')->sole();
    }

    private function incomeId(): string
    {
        return $this->user->transactions()->where('kind', 'income')->value('client_id');
    }

    public function test_the_uncategorized_filter_shows_only_entries_without_a_category(): void
    {
        $this->user->transactions()->where('client_id', 'txn-s-002')->update(['category_id' => null]);

        $page = Livewire::test('pages::ledger.activity')->set('categoryId', 'none');

        $this->assertSame(['txn-s-002'], array_map(fn ($t) => $t->id, $page->get('matching')));
        $page->assertSee('1 entry');
    }

    public function test_ticked_entries_get_one_category_and_entries_of_the_wrong_kind_are_left(): void
    {
        $income = $this->incomeId();

        Livewire::test('pages::ledger.activity')
            ->set('selected', ['txn-s-002', 'txn-s-003', $income, 'txn-t-131'])
            ->set('bulkCategoryId', 'cat-groceries')
            ->call('bulkCategorize')
            ->assertSet('selected', [])
            ->assertDispatched('toast-show');

        $this->assertSame('cat-groceries', $this->txn('txn-s-002')->category?->client_id);
        $this->assertSame('cat-groceries', $this->txn('txn-s-003')->category?->client_id);
        $this->assertNotSame('cat-groceries', $this->txn($income)->category?->client_id);
        $this->assertNull($this->txn('txn-t-131')->category_id);
        // Nothing else about the entry changed.
        $this->assertSame('acc-cash', $this->txn('txn-s-003')->account->client_id);
    }

    public function test_ticked_entries_move_to_another_account_but_transfers_stay(): void
    {
        $before = $this->txn('txn-t-131')->account->client_id;

        Livewire::test('pages::ledger.activity')
            ->set('selected', ['txn-s-002', 'txn-s-001', 'txn-t-131'])
            ->call('bulkMoveAccount')
            ->assertHasErrors('bulkAccountId')
            ->set('bulkAccountId', 'acc-cash')
            ->call('bulkMoveAccount');

        $this->assertSame('acc-cash', $this->txn('txn-s-002')->account->client_id);
        $this->assertSame('acc-cash', $this->txn('txn-s-001')->account->client_id);
        $this->assertSame($before, $this->txn('txn-t-131')->account->client_id);
    }

    public function test_ticked_entries_are_deleted_and_a_transfer_goes_with_its_other_half(): void
    {
        $transferId = $this->txn('txn-t-131')->transfer_id;
        $count = $this->user->transactions()->count();

        Livewire::test('pages::ledger.activity')
            ->set('selected', ['txn-s-002', 'txn-t-131'])
            ->call('bulkDelete')
            ->assertSet('selected', []);

        $this->assertFalse($this->user->transactions()->where('client_id', 'txn-s-002')->exists());
        $this->assertFalse($this->user->transactions()->where('transfer_id', $transferId)->exists());
        $this->assertSame($count - 3, $this->user->transactions()->count());
    }

    public function test_select_all_ticks_what_is_shown_and_a_new_filter_clears_the_ticks(): void
    {
        $page = Livewire::test('pages::ledger.activity')
            ->call('toggleSelecting')
            ->set('filter', 'transfers')
            ->call('toggleShown');

        $ticked = $page->get('selected');
        $this->assertNotEmpty($ticked);
        $this->assertSame($this->user->transactions()->where('kind', 'transfer')->count(), count($ticked));
        $page->assertSee(count($ticked).' selected');

        $page->call('toggleShown')->assertSet('selected', []);
        $page->call('toggleShown')->set('filter', 'all')->assertSet('selected', []);
    }

    public function test_checkboxes_only_show_after_select_is_pressed(): void
    {
        Livewire::test('pages::ledger.activity')
            ->assertSee('data-test="activity-selecting"', false)
            ->assertDontSee('data-test="activity-select"', false)
            ->assertDontSee('data-test="bulk-bar"', false)
            ->call('toggleSelecting')
            ->assertSet('selecting', true)
            ->assertSee('data-test="activity-select"', false)
            ->assertSee('Select all shown')
            ->set('selected', ['txn-s-002'])
            ->call('toggleSelecting')
            ->assertSet('selecting', false)
            ->assertSet('selected', [])
            ->assertDontSee('data-test="activity-select"', false);
    }

    public function test_another_users_entries_cannot_be_changed(): void
    {
        $other = User::factory()->create();
        $other->accounts()->create(['client_id' => 'acc-theirs', 'name' => 'Theirs', 'kind' => 'checking', 'opening_cents' => 0]);
        $other->transactions()->create(['client_id' => 'txn-theirs', 'date' => '2026-09-17', 'account_id' => $other->accounts()->value('id'), 'amount_cents' => -500, 'kind' => 'expense']);

        Livewire::test('pages::ledger.activity')->set('selected', ['txn-theirs'])->call('bulkDelete');

        $this->assertTrue($other->transactions()->where('client_id', 'txn-theirs')->exists());
    }
}
