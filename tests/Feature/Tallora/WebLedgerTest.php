<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\RestoreBackup;
use App\Models\User;
use App\Tallora\Day;
use App\Tallora\Today;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The web's Today, Activity and entry dialog, on the app's sample ledger as
 * of its pinned date (18 Sep 2026), so the figures can be checked against the
 * app's own.
 */
class WebLedgerTest extends TestCase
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

    public function test_today_shows_the_apps_figures(): void
    {
        $this->get(route('today'))
            ->assertOk()
            ->assertSee('Friday, 18 September 2026')
            // perDay 1789, left 23262, total 289923 in the parity fixture.
            ->assertSee('$17.89')
            ->assertSee('$232.62')
            ->assertSee('$2,899.23')
            ->assertSee('Lunch at the desk')
            ->assertSee('Corner shop')
            ->assertSee('2 entries');
    }

    public function test_today_is_the_users_own_date(): void
    {
        // 02:00 UTC on the 19th is still the evening of the 18th in New York.
        $this->travelTo(now()->setDate(2026, 9, 19)->setTime(2, 0));

        $this->assertSame('2026-09-19', Day::encode(Today::for($this->user)));

        $this->user->forceFill(['timezone' => 'America/New_York'])->save();
        $this->assertSame('2026-09-18', Day::encode(Today::for($this->user)));
    }

    public function test_the_browser_reports_its_timezone(): void
    {
        $this->postJson(route('timezone'), ['timezone' => 'Asia/Seoul'])->assertExactJson(['changed' => true]);
        $this->assertSame('Asia/Seoul', $this->user->refresh()->timezone);

        $this->postJson(route('timezone'), ['timezone' => 'Asia/Seoul'])->assertExactJson(['changed' => false]);
        $this->postJson(route('timezone'), ['timezone' => 'Mars/Olympus'])->assertUnprocessable();
    }

    public function test_activity_filters_and_searches(): void
    {
        $this->get(route('activity'))->assertOk()->assertSee('158 entries');

        Livewire::test('pages::ledger.activity')
            ->set('filter', 'transfers')
            ->assertSee('Cash for the week')
            ->assertDontSee('Lunch at the desk')
            ->set('filter', 'all')
            ->set('query', 'corner shop')
            ->assertSee('Corner shop')
            ->assertDontSee('Lunch at the desk')
            ->call('clearNarrowing')
            ->assertSet('query', '')
            ->assertSee('Lunch at the desk');
    }

    public function test_an_expense_can_be_added_and_shows_on_today(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open')
            ->assertSet('date', '2026-09-18')
            ->assertSet('accountId', 'acc-everyday')
            ->set('amount', '12.50')
            ->set('categoryId', 'cat-groceries')
            ->set('note', '  Bread  ')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('ledger-changed');

        $txn = $this->user->transactions()->where('note', 'Bread')->sole();
        $this->assertSame(-1250, $txn->amount_cents);
        $this->assertMatchesRegularExpression('/^txn-[0-9a-z]+-\d{3}$/', $txn->client_id);

        // 17.89/day less 12.50 over 13 days.
        $this->get(route('today'))->assertSee('Bread')->assertSee('$16.93');
    }

    public function test_income_is_saved_as_a_positive_amount_under_an_income_category(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open')
            ->set('kind', 'income')
            ->assertSet('categoryId', 'cat-freelance')
            ->set('amount', '300')
            ->set('note', 'Logo job')
            ->call('save')
            ->assertHasNoErrors();

        $txn = $this->user->transactions()->where('note', 'Logo job')->sole();
        $this->assertSame(30000, $txn->amount_cents);
        $this->assertSame('cat-freelance', $txn->category?->client_id);
    }

    public function test_bad_input_is_refused_on_the_field(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open')
            ->set('amount', '12.345')
            ->call('save')
            ->assertHasErrors('amount')
            ->set('amount', '5')
            ->set('categoryId', null)
            ->call('save')
            ->assertHasErrors('categoryId');

        Livewire::test('ledger.entry-form')
            ->call('open')
            ->set('kind', 'transfer')
            ->set('amount', '5')
            ->set('toAccountId', 'acc-everyday')
            ->call('save')
            ->assertHasErrors('toAccountId');
    }

    public function test_an_entry_can_be_edited_and_deleted(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-s-002')
            ->assertSet('editingId', 'txn-s-002')
            ->assertSet('viewing', true)
            ->assertSee('Edit')
            ->assertDontSee('data-test="entry-save"', false)
            ->call('edit')
            ->assertSet('viewing', false)
            ->assertSet('amount', '12.50')
            ->assertSet('kind', 'expense')
            ->set('amount', '20')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(-2000, $this->user->transactions()->where('client_id', 'txn-s-002')->sole()->amount_cents);

        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-s-002')
            ->call('delete')
            ->assertDispatched('ledger-changed');

        $this->assertFalse($this->user->transactions()->where('client_id', 'txn-s-002')->exists());
    }

    public function test_an_entry_opens_as_its_details_and_cancel_goes_back_to_them(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-s-002')
            ->assertSee('data-test="entry-details"', false)
            ->assertSee('−$12.50')
            ->call('edit')
            ->assertSee('data-test="entry-save"', false)
            ->set('amount', '99')
            ->call('cancelEdit')
            ->assertSet('viewing', true)
            ->assertSet('amount', '12.50');

        $this->assertSame(-1250, $this->user->transactions()->where('client_id', 'txn-s-002')->sole()->amount_cents);

        // A new entry goes straight to the form.
        Livewire::test('ledger.entry-form')->call('open')->assertSet('viewing', false)->assertSee('data-test="entry-save"', false);
    }

    public function test_comments_can_be_added_to_an_entry_and_deleted(): void
    {
        $page = Livewire::test('ledger.entry-form')
            ->call('open', 'txn-s-002')
            ->call('addComment')
            ->assertHasErrors('comment')
            ->set('comment', "  Split with Sam,\nhe owes me half  ")
            ->call('addComment')
            ->assertHasNoErrors()
            ->assertSet('comment', '')
            ->assertSee('he owes me half');

        $comment = $this->user->transactions()->where('client_id', 'txn-s-002')->sole()->comments()->sole();
        $this->assertSame("Split with Sam,\nhe owes me half", $comment->body);
        $this->assertSame($this->user->id, $comment->user_id);

        // Reopening shows it; another user's attempt to delete it does nothing.
        Livewire::test('ledger.entry-form')->call('open', 'txn-s-002')->assertSee('Split with Sam');

        $other = User::factory()->create();
        Livewire::actingAs($other)->test('ledger.entry-form')->call('deleteComment', $comment->id);
        $this->assertModelExists($comment);

        $this->actingAs($this->user);
        $page->call('deleteComment', $comment->id)->assertDontSee('Split with Sam');
        $this->assertModelMissing($comment);

        // Deleting the entry takes its comments with it.
        Livewire::test('ledger.entry-form')->call('open', 'txn-s-002')->set('comment', 'Again')->call('addComment')->call('delete');
        $this->assertDatabaseCount('transaction_comments', 0);
    }

    public function test_a_transfer_is_added_as_a_pair_and_deleted_as_one(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open')
            ->set('kind', 'transfer')
            ->set('accountId', 'acc-everyday')
            ->set('toAccountId', 'acc-savings')
            ->set('amount', '100')
            ->call('save')
            ->assertHasNoErrors();

        $pair = $this->user->transactions()->whereDate('date', '2026-09-18')->whereNotNull('transfer_id')->get();
        $this->assertCount(2, $pair);
        $this->assertSame([-10000, 10000], $pair->pluck('amount_cents')->sort()->values()->all());
        $this->assertStringStartsWith('xfer-', $pair->first()->transfer_id);

        // Opening either half shows the transfer, from the outgoing account to the incoming one.
        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-t-131')
            ->assertSet('transferId', 'xfer-129')
            ->assertSet('accountId', 'acc-everyday')
            ->assertSet('toAccountId', 'acc-cash')
            ->assertSee('Delete transfer')
            ->call('delete');

        $this->assertFalse($this->user->transactions()->where('transfer_id', 'xfer-129')->exists());
    }

    public function test_another_users_records_cannot_be_used(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other);

        Livewire::test('ledger.entry-form')
            ->call('open')
            ->set('accountId', 'acc-everyday')
            ->set('categoryId', 'cat-groceries')
            ->set('amount', '5')
            ->call('save')
            ->assertHasErrors(['accountId', 'categoryId']);

        $this->assertSame(0, $other->transactions()->count());
    }

    public function test_an_empty_ledger_says_what_is_missing(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('today'))->assertOk()->assertSee('No budget set yet');
        $this->get(route('activity'))->assertOk()->assertSee('Nothing entered yet');
    }
}
