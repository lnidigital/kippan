<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\RestoreBackup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Making an entry repeat from the entry form, on the app's sample ledger
 * (Friday 18 Sep 2026).
 */
class WebEntryRepeatsTest extends TestCase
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

    public function test_a_new_entry_can_repeat_monthly_from_its_date(): void
    {
        $rules = $this->user->billRules()->count();

        Livewire::test('ledger.entry-form')
            ->call('open')
            ->set('amount', '15.49')
            ->set('categoryId', 'cat-fun')
            ->set('note', 'Netflix')
            ->assertDontSee('Monthly on the 18th')
            ->set('repeats', true)
            ->assertSee('Monthly on the 18th')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('ledger-changed');

        $this->assertSame(-1549, $this->user->transactions()->where('note', 'Netflix')->sole()->amount_cents);

        $rule = $this->user->billRules()->where('name', 'Netflix')->sole();
        $this->assertSame($rules + 1, $this->user->billRules()->count());
        $this->assertSame(
            [-1549, 'monthly', 18, '2026-09-19', 'cat-fun'],
            [$rule->amount_cents, $rule->cadence->value, $rule->anchor_day, $rule->starts_on->toDateString(), $rule->category?->client_id],
        );

        // Expected next on 18 Oct, not again today.
        $upcoming = array_map(fn ($o) => [$o->date->format('Y-m-d'), $o->rule->name], Livewire::test('pages::ledger.today')->instance()->ledger->upcoming(31));
        $this->assertContains(['2026-10-18', 'Netflix'], $upcoming);
        $this->assertNotContains(['2026-09-18', 'Netflix'], $upcoming);
    }

    public function test_weekly_and_yearly_read_the_weekday_and_the_date(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open')
            ->set('amount', '10')
            ->set('categoryId', 'cat-fun')
            ->set('note', 'Climbing')
            ->set('repeats', true)
            ->set('cadence', 'weekly')
            ->assertSee('Every Friday')
            ->call('save');

        Livewire::test('ledger.entry-form')
            ->call('open')
            ->set('kind', 'income')
            ->set('amount', '120')
            ->set('date', '2026-09-02')
            ->set('note', '')
            ->set('repeats', true)
            ->set('cadence', 'yearly')
            ->assertSee('Every 2 September')
            ->call('save')
            ->assertHasNoErrors();

        $weekly = $this->user->billRules()->where('name', 'Climbing')->sole();
        $this->assertSame(['weekly', 5], [$weekly->cadence->value, $weekly->anchor_day]);

        // No note: the rule is named for the category, and money in stays positive.
        $yearly = $this->user->billRules()->where('cadence', 'yearly')->where('amount_cents', 12000)->sole();
        $this->assertSame([2, 9, '2026-09-03'], [$yearly->anchor_day, $yearly->anchor_month, $yearly->starts_on->toDateString()]);
        $this->assertSame($yearly->category?->name, $yearly->name);
    }

    public function test_an_entry_without_repeats_adds_no_rule_and_a_transfer_cannot_repeat(): void
    {
        $rules = $this->user->billRules()->count();

        Livewire::test('ledger.entry-form')->call('open')->set('amount', '4')->set('categoryId', 'cat-fun')->call('save');
        Livewire::test('ledger.entry-form')->call('open')->set('kind', 'transfer')->assertDontSee('Repeats');

        $this->assertSame($rules, $this->user->billRules()->count());
    }
}
