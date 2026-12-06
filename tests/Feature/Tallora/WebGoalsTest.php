<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\RestoreBackup;
use App\Actions\Tallora\UpsertCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Goals on the app's sample ledger (18 Sep 2026, periods from the 1st),
 * whose safe to spend is $17.89 a day.
 */
class WebGoalsTest extends TestCase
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
        (new UpsertCategory)->handle($this->user, 'cat-japan', ['name' => 'Japan trip', 'hueIndex' => 4, 'isIncome' => false]);

        $this->travelTo(now()->setDate(2026, 9, 18)->setTime(12, 0));
        $this->actingAs($this->user);
    }

    private function addTripGoal(): void
    {
        Livewire::test('pages::ledger.budgets')
            ->call('newEnvelope', 'cat-japan', true)
            ->assertSet('isGoal', true)
            ->set('target', '3000')
            ->set('targetDate', '2027-06-30')
            ->set('allowance', '400')
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_a_goal_is_made_from_budgets_and_kept_out_of_safe_to_spend(): void
    {
        $this->addTripGoal();

        $goal = $this->user->envelopes()->whereHas('category', fn ($q) => $q->where('client_id', 'cat-japan'))->sole();
        $this->assertSame([300000, '2027-06-30', '2026-09-18', 40000], [$goal->target_cents, $goal->target_date->toDateString(), $goal->starts_on->toDateString(), $goal->budget_cents]);

        // Spending from the goal's category comes out of the goal, not today's allowance.
        $this->user->transactions()->create([
            'client_id' => 'txn-japan-1',
            'date' => '2026-09-17',
            'account_id' => $this->user->accounts()->where('client_id', 'acc-everyday')->value('id'),
            'amount_cents' => -15000,
            'kind' => 'expense',
            'category_id' => $this->user->categories()->where('client_id', 'cat-japan')->value('id'),
            'note' => 'Rail pass deposit',
        ]);

        Livewire::test('pages::ledger.today')->assertSee('$17.89');

        // $400 set aside, $150 spent; $2,750 to go over the 9 periods to June at $400 is 7: on pace.
        Livewire::test('pages::ledger.budgets')
            ->assertSee('Goals')
            ->assertSee('$250.00')
            ->assertSee('of $3,000.00')
            ->assertSee('On pace')
            ->assertSee('reached by Apr 2027');
    }

    public function test_a_goal_behind_its_date_says_what_it_needs(): void
    {
        $this->addTripGoal();

        $page = Livewire::test('pages::ledger.budgets');
        $id = $this->user->envelopes()->where('target_cents', 300000)->value('client_id');

        // $100 a period would take 29 periods; $2,900 over 9 is $322.23.
        $page->call('openEnvelope', $id)
            ->assertSet('isGoal', true)
            ->assertSet('target', '3000.00')
            ->set('allowance', '100')
            ->call('save')
            ->assertSee('Behind')
            ->assertSee('Needs $322.23 a period');
    }

    public function test_a_goal_needs_a_target_and_a_date_not_in_the_past(): void
    {
        Livewire::test('pages::ledger.budgets')
            ->call('newEnvelope', 'cat-japan', true)
            ->set('allowance', '400')
            ->call('save')
            ->assertHasErrors('target')
            ->set('target', '3000')
            ->set('targetDate', '2026-01-01')
            ->call('save')
            ->assertHasErrors('targetDate');

        $this->assertSame(0, $this->user->envelopes()->whereNotNull('target_cents')->count());
    }

    public function test_turning_a_goal_back_into_an_envelope_clears_the_target(): void
    {
        $this->addTripGoal();
        $id = $this->user->envelopes()->where('target_cents', 300000)->value('client_id');

        Livewire::test('pages::ledger.budgets')->call('openEnvelope', $id)->set('isGoal', false)->call('save')->assertHasNoErrors();

        $envelope = $this->user->envelopes()->where('client_id', $id)->sole();
        $this->assertSame([null, null, null], [$envelope->target_cents, $envelope->target_date, $envelope->starts_on]);
    }

    public function test_the_api_carries_goals_to_and_from_the_app(): void
    {
        Sanctum::actingAs($this->user);

        $this->putJson('/api/v1/envelopes/env-japan', [
            'categoryId' => 'cat-japan', 'budgetCents' => 40000, 'targetCents' => 300000, 'targetDate' => '2027-06-30', 'startsOn' => '2026-08-01',
        ])->assertSuccessful();

        $this->getJson('/api/v1/envelopes/env-japan')
            ->assertJsonPath('data.targetCents', 300000)
            ->assertJsonPath('data.targetDate', '2027-06-30')
            ->assertJsonPath('data.startsOn', '2026-08-01');

        // An ordinary envelope has none of the goal fields.
        $this->getJson('/api/v1/envelopes/env-groceries')->assertJsonMissingPath('data.targetCents');
    }
}
