<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\RestoreBackup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The web's Budgets and the setup pages under Me, on the app's sample ledger
 * as of its pinned date (Friday 18 Sep 2026).
 */
class WebSetupTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/cashflow_parity.json')), true, flags: JSON_THROW_ON_ERROR);
        $scenario = collect($fixture['scenarios'])->firstWhere('name', 'sample');

        $this->user = User::factory()->withLedgerSettings($scenario['periodStartDay'])->create();
        $this->user->forceFill(['timezone' => 'UTC'])->save();
        (new RestoreBackup)->handle($this->user, $scenario['stores']);

        $this->travelTo(now()->setDate(2026, 9, 18)->setTime(12, 0));
        $this->actingAs($this->user);
    }

    public function test_every_page_opens(): void
    {
        foreach (['today', 'activity', 'budgets', 'insights', 'ledger.accounts', 'ledger.categories', 'ledger.bills', 'ledger.settings', 'ledger.data'] as $route) {
            // A Blade directive inside a component tag is passed through as
            // text, where the browser then fails to run it.
            $this->get(route($route))
                ->assertOk()
                ->assertDontSee('@js(', false)
                ->assertDontSee('@class(', false);
        }
    }

    public function test_budgets_shows_each_envelope_with_the_apps_figures(): void
    {
        $this->get(route('budgets'))
            ->assertSee('Eating out')
            // env-eating-out: 70.30 spent of 120.00, 49.70 left.
            ->assertSee('$49.70')
            ->assertSee('$70.30 of $120.00')
            // env-fun carries 88.00 in from earlier periods.
            ->assertSee('+$88.00 carried in')
            // Spending categories without an envelope are offered.
            ->assertSee('No budget yet')
            ->assertSee('Home');
    }

    public function test_an_envelope_can_be_added_changed_and_removed(): void
    {
        Livewire::test('pages::ledger.budgets')
            ->call('newEnvelope', 'cat-home')
            ->set('allowance', '80')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('ledger-changed');

        $envelope = $this->user->envelopes()->whereHas('category', fn ($q) => $q->where('client_id', 'cat-home'))->sole();
        $this->assertSame(8000, $envelope->budget_cents);
        $this->assertStringStartsWith('env-', $envelope->client_id);

        Livewire::test('pages::ledger.budgets')
            ->call('openEnvelope', 'env-groceries')
            ->assertSet('allowance', '340.00')
            ->set('allowance', '400')
            ->set('rollover', true)
            ->call('save')
            ->assertHasNoErrors();

        $groceries = $this->user->envelopes()->where('client_id', 'env-groceries')->sole();
        $this->assertSame(40000, $groceries->budget_cents);
        $this->assertTrue((bool) $groceries->rollover);

        Livewire::test('pages::ledger.budgets')
            ->call('openEnvelope', 'env-groceries')
            ->call('remove');

        $this->assertFalse($this->user->envelopes()->where('client_id', 'env-groceries')->exists());

        Livewire::test('pages::ledger.budgets')
            ->call('newEnvelope', 'cat-rent')
            ->set('allowance', 'lots')
            ->call('save')
            ->assertHasErrors('allowance');
    }

    public function test_accounts_can_be_added_edited_and_archived_but_not_deleted_with_history(): void
    {
        Livewire::test('pages::settings.accounts')
            ->call('create')
            ->set('name', 'Visa')
            ->set('kind', 'card')
            ->set('opening', '-450.00')
            ->call('save')
            ->assertHasNoErrors();

        $visa = $this->user->accounts()->where('name', 'Visa')->sole();
        $this->assertSame(-45000, $visa->opening_cents);

        // Unused, so it can go.
        Livewire::test('pages::settings.accounts')
            ->call('edit', $visa->client_id)
            ->assertSee('Delete')
            ->call('delete');
        $this->assertFalse($this->user->accounts()->where('name', 'Visa')->exists());

        // Has entries: archived instead, and refused if deleted anyway.
        Livewire::test('pages::settings.accounts')
            ->call('edit', 'acc-cash')
            ->call('delete')
            ->assertHasErrors('archived')
            ->set('archived', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue((bool) $this->user->accounts()->where('client_id', 'acc-cash')->value('archived'));
        $this->get(route('ledger.accounts'))->assertSee('Archived');
    }

    public function test_categories_can_be_added_and_deleted_leaving_entries_uncategorized(): void
    {
        Livewire::test('pages::settings.categories')
            ->call('create', true)
            ->assertSet('isIncome', true)
            ->set('name', 'Gifts')
            ->set('hueIndex', 3)
            ->call('save')
            ->assertHasNoErrors();

        $gifts = $this->user->categories()->where('name', 'Gifts')->sole();
        $this->assertTrue((bool) $gifts->is_income);
        $this->assertSame(3, $gifts->hue_index);

        $used = $this->user->transactions()->whereHas('category', fn ($q) => $q->where('client_id', 'cat-groceries'))->count();
        $this->assertGreaterThan(0, $used);

        Livewire::test('pages::settings.categories')
            ->call('edit', 'cat-groceries')
            ->call('delete');

        $this->assertFalse($this->user->categories()->where('client_id', 'cat-groceries')->exists());
        $this->assertFalse($this->user->envelopes()->where('client_id', 'env-groceries')->exists());
        $this->assertSame(158, $this->user->transactions()->count());
    }

    public function test_recurring_rules_can_be_added_paused_and_deleted(): void
    {
        $this->get(route('ledger.bills'))
            ->assertSee('Every Thursday · next 24 Sep')
            ->assertSee('Monthly on the 1st');

        Livewire::test('pages::settings.recurring')
            ->call('create')
            ->set('name', 'Gym')
            ->set('amount', '35')
            ->set('cadence', 'monthly')
            ->set('anchorDay', 31)
            ->assertSee('Wed, 30 Sep')
            ->assertSee('Sat, 31 Oct')
            ->call('save')
            ->assertHasNoErrors();

        $gym = $this->user->billRules()->where('name', 'Gym')->sole();
        $this->assertSame(-3500, $gym->amount_cents);
        $this->assertSame('2026-09-18', $gym->starts_on->format('Y-m-d'));

        Livewire::test('pages::settings.recurring')
            ->call('create')
            ->set('name', 'Salary')
            ->set('direction', 'in')
            ->assertSet('categoryId', 'cat-freelance')
            ->set('amount', '2500')
            ->set('cadence', 'weekly')
            ->set('anchorDay', 5)
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(250000, $this->user->billRules()->where('name', 'Salary')->where('cadence', 'weekly')->sole()->amount_cents);

        Livewire::test('pages::settings.recurring')->call('togglePause', 'bill-rent');
        $this->assertTrue((bool) $this->user->billRules()->where('client_id', 'bill-rent')->value('paused'));
        $this->get(route('ledger.bills'))->assertSee('Paused — no dates until you resume it');

        Livewire::test('pages::settings.recurring')
            ->call('edit', 'bill-rent')
            ->call('delete');
        $this->assertFalse($this->user->billRules()->where('client_id', 'bill-rent')->exists());

        Livewire::test('pages::settings.recurring')
            ->call('create')
            ->set('name', '')
            ->call('save')
            ->assertHasErrors(['name', 'amount']);
    }

    public function test_period_and_currency_are_saved_and_change_the_figures(): void
    {
        Livewire::test('pages::settings.ledger')
            ->assertSet('periodStartDay', 1)
            ->set('periodStartDay', 25)
            ->set('currencySymbol', '£')
            ->call('save')
            ->assertHasNoErrors();

        $this->user->refresh();
        $this->assertSame(25, $this->user->organization()->refresh()->period_start_day);
        $this->assertSame('£', $this->user->organization()->currency_symbol);

        $this->get(route('ledger.settings'))->assertSee('25 August 2026 to 24 September 2026');
        $this->get(route('today'))->assertSee('£');

        Livewire::test('pages::settings.ledger')
            ->set('periodStartDay', 30)
            ->call('save')
            ->assertHasErrors('periodStartDay');
    }
}
