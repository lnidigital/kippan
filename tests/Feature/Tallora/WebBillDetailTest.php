<?php

namespace Tests\Feature\Tallora;

use App\Models\User;
use App\Tallora\Day;
use App\Tallora\Recurring\RuleHistory;
use App\Tallora\Today;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TestLedgerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A recurring rule's details from Today, on the test ledger for 7 Dec 2026.
 */
class WebBillDetailTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(12, 0));
        $this->user = User::factory()->create(['email' => DatabaseSeeder::ADMIN_EMAIL]);
        $this->seed(TestLedgerSeeder::class);
        $this->actingAs($this->user);
    }

    public function test_today_rows_open_the_rules_details(): void
    {
        $this->get(route('today'))->assertOk()->assertSee('open-bill', false)->assertSee('data-test="coming-up-row"', false);
    }

    public function test_each_paycheck_rule_finds_only_its_own_charges(): void
    {
        $ledger = Today::ledger($this->user);
        $history = new RuleHistory($ledger);
        $rules = collect($ledger->bills())->keyBy('id');

        $first = $history->charges($rules['bill-pay-1']);
        $fifteenth = $history->charges($rules['bill-pay-15']);

        // 1 Sep to 7 Dec: four 1sts and three 15ths.
        $this->assertSame(['2026-12-01', '2026-11-01', '2026-10-01', '2026-09-01'], array_map(fn ($t) => Day::encode($t->date), $first));
        $this->assertSame(['2026-11-15', '2026-10-15', '2026-09-15'], array_map(fn ($t) => Day::encode($t->date), $fifteenth));

        // Rent doesn't pick up the paychecks on the same day, nor any spending.
        $rent = $history->charges($rules['bill-rent']);
        $this->assertCount(4, $rent);
        $this->assertSame(['Rent'], array_values(array_unique(array_map(fn ($t) => $t->note, $rent))));
    }

    public function test_the_modal_shows_the_rule_its_next_dates_and_past_charges(): void
    {
        Livewire::test('ledger.bill-detail')
            ->call('open', 'bill-spotify')
            ->assertSee('Spotify')
            ->assertSee('Monthly on the 8th')
            ->assertSee('8 Dec')
            ->assertSee('Previous charges')
            ->assertSee('3 charges')
            ->assertSee('The last charge was $12.99, but this rule expects $11.99.');

        Livewire::test('ledger.bill-detail')
            ->call('open', 'bill-car-insurance')
            ->assertSee('No past entries look like this one yet.')
            ->assertDontSee('data-test="bill-price-changed"', false);
    }

    public function test_another_users_rule_does_not_open(): void
    {
        Livewire::test('ledger.bill-detail')->call('open', 'bill-nope')->assertDontSee('Previous charges');
    }
}
