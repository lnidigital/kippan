<?php

namespace Tests\Feature\Tallora;

use App\Models\CardPerk;
use App\Models\User;
use App\Notifications\MentionedOnPerk;
use App\Tallora\Perks\CreditTracker;
use App\Tallora\Today;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class CardPerksTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-26 12:00:00');
        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $card = $this->user->accounts()->create(['client_id' => 'acc-amex', 'name' => 'Amex Platinum', 'kind' => 'card', 'opening_cents' => 0]);
        $this->user->accounts()->create(['client_id' => 'acc-chk', 'name' => 'Checking', 'kind' => 'checking', 'opening_cents' => 0]);
        $this->user->categories()->create(['client_id' => 'cat-eat', 'name' => 'Eating out', 'kind' => 'expense', 'hue_index' => 1]);
        $this->user->categories()->create(['client_id' => 'cat-travel', 'name' => 'Travel', 'kind' => 'expense', 'hue_index' => 2]);

        $rows = [
            ['txn-1', '2026-12-03', -1200, 'UBER *TRIP', null],
            ['txn-2', '2026-11-20', -1500, 'Uber Eats', null],      // last month: not this period
            ['txn-3', '2026-12-10', -30000, 'Delta', 'cat-travel'],
        ];
        foreach ($rows as [$id, $date, $cents, $note, $cat]) {
            $this->user->transactions()->create(['client_id' => $id, 'date' => $date, 'account_id' => $card->id,
                'amount_cents' => $cents, 'kind' => 'expense', 'note' => $note,
                'category_id' => $cat ? $this->user->categories()->where('client_id', $cat)->value('id') : null]);
        }
    }

    private function perk(array $values): CardPerk
    {
        return $this->user->organization()->cardPerks()->create($values + ['account_client_id' => 'acc-amex']);
    }

    public function test_periods_are_calendar_ones(): void
    {
        $day = new DateTimeImmutable('2026-08-15');
        $fmt = fn ($w) => $w[0]->format('Y-m-d').'..'.$w[1]->format('Y-m-d');

        $this->assertSame('2026-08-01..2026-08-31', $fmt(CreditTracker::window('monthly', $day)));
        $this->assertSame('2026-07-01..2026-09-30', $fmt(CreditTracker::window('quarterly', $day)));
        $this->assertSame('2026-07-01..2026-12-31', $fmt(CreditTracker::window('semiannual', $day)));
        $this->assertSame('2026-01-01..2026-12-31', $fmt(CreditTracker::window('yearly', $day)));
    }

    public function test_credits_count_this_periods_spending_by_merchant_or_category(): void
    {
        $uber = $this->perk(['kind' => 'credit', 'name' => 'Uber Cash', 'amount_cents' => 1500, 'cadence' => 'monthly', 'merchant' => 'uber']);
        $airline = $this->perk(['kind' => 'credit', 'name' => 'Airline fee', 'amount_cents' => 20000, 'cadence' => 'yearly', 'category_client_id' => 'cat-travel']);
        $this->perk(['kind' => 'credit', 'name' => 'Untracked', 'amount_cents' => 500, 'cadence' => 'monthly']);
        $this->perk(['kind' => 'credit', 'name' => 'Old card', 'amount_cents' => 500, 'cadence' => 'monthly', 'account_client_id' => 'acc-gone']);

        $states = collect(CreditTracker::states(Today::ledger($this->user), $this->user->organization()->cardPerks()->get()))->keyBy(fn ($s) => $s->perk->name);

        $this->assertCount(3, $states, 'a perk whose card is gone is left out');
        $this->assertSame(1200, $states['Uber Cash']->usedCents);
        $this->assertSame(300, $states['Uber Cash']->leftCents());
        $this->assertTrue($states['Uber Cash']->endingSoon(), '5 days left of a monthly credit');
        $this->assertSame(30000, $states['Airline fee']->usedCents);
        $this->assertSame(0, $states['Airline fee']->leftCents(), 'used past the amount is fully used, never negative');
        $this->assertFalse($states['Airline fee']->endingSoon());
        $this->assertFalse($states['Untracked']->tracked);
        $this->assertSame($uber->id, $states->first()->perk->id, 'ending soon comes first');
        unset($airline);
    }

    public function test_perks_are_added_by_hand_and_today_warns_before_a_credit_resets(): void
    {
        Livewire::test('pages::settings.perks')
            ->call('create', 'acc-amex', 'credit')
            ->set('name', 'Uber Cash')
            ->set('amount', '15.00')
            ->set('cadence', 'monthly')
            ->set('merchant', 'Uber')
            ->call('save')
            ->assertHasNoErrors()
            ->call('create', 'acc-amex', 'reward')
            ->set('name', '5X flights')
            ->set('rate', '5')
            ->set('category', 'cat-travel')
            ->call('save')
            ->assertHasNoErrors()
            ->call('create', 'acc-chk', 'fee')     // not a card
            ->set('name', 'Fee')
            ->set('amount', '95')
            ->call('save')
            ->assertHasErrors('account')
            ->assertSee('Uber Cash')
            ->assertSee('$3.00 left')
            ->assertSee('5% · Travel');

        $reward = CardPerk::where('kind', 'reward')->sole();
        $this->assertSame(500, $reward->rate_bp);
        $this->assertSame('cat-travel', $reward->category_client_id);

        Livewire::test('pages::ledger.today')
            ->assertSeeHtml('data-test="credits-ending"')
            ->assertSee('Uber Cash')
            ->assertSee('ends in 5 days');
    }

    public function test_the_perks_page_lists_everything_and_today_shows_three(): void
    {
        $this->get(route('perks'))->assertOk()->assertSee('No card perks yet');
        $this->get(route('today'))->assertDontSee('data-test="nav-perks"', false);

        foreach (['Uber Cash', 'Dining credit', 'Saks', 'Streaming', 'Wireless'] as $i => $name) {
            $this->perk(['kind' => 'credit', 'name' => $name, 'amount_cents' => 1000 + $i, 'cadence' => 'monthly', 'merchant' => 'Shop'.$i]);
        }
        $this->perk(['kind' => 'reward', 'name' => '5X flights', 'rate_bp' => 500, 'category_client_id' => 'cat-travel']);
        $this->perk(['kind' => 'fee', 'name' => 'Annual fee', 'amount_cents' => 69500, 'month' => 3]);

        Livewire::test('pages::ledger.perks')
            ->assertSee(['Uber Cash', 'Wireless', '5% · Travel', '$695.00 a year', 'Amex Platinum'])
            ->assertSeeHtml('href="'.route('ledger.perks').'"');
        $this->assertSame(5, substr_count(Livewire::test('pages::ledger.perks')->html(), 'data-test="perks-credit"'));

        // Five credits end this month: Today shows three and links to the Perks page.
        $today = Livewire::test('pages::ledger.today')
            ->assertSee('Card perks · 2 more')
            ->assertSeeHtml('href="'.route('perks').'"');
        $this->assertSame(3, substr_count($today->html(), 'wire:key="ending-'));
        $this->get(route('today'))->assertSee('data-test="nav-perks"', false);
        // Nothing was entered on this test day, so Logged today stays out of the way.
        $today->assertDontSeeHtml('data-test="logged-today"');
    }

    public function test_a_perk_opens_with_its_use_and_comments(): void
    {
        $uber = $this->perk(['kind' => 'credit', 'name' => 'Uber Cash', 'amount_cents' => 1500, 'cadence' => 'monthly', 'merchant' => 'uber']);
        $jane = User::factory()->create(['name' => 'Jane Doe']);
        $this->user->organization()->users()->attach($jane, ['role' => 'member']);
        Notification::fake();

        $page = Livewire::test('pages::ledger.perks')
            ->call('show', $uber->id)
            ->assertSet('perkId', $uber->id)
            ->assertSee('$3.00 left')
            ->assertSee('UBER *TRIP')
            ->assertDontSee('Uber Eats')          // last month's
            ->set('comment', '@Jane Doe I used this one already')
            ->call('addComment')
            ->assertHasNoErrors()
            ->assertSee('I used this one already');

        Notification::assertSentTo($jane, MentionedOnPerk::class);
        $this->assertSame(1, $uber->comments()->count());

        // Someone else's perk id can't be opened, and the address opens a perk.
        $other = CardPerk::create(['organization_id' => User::factory()->create()->organization()->id, 'account_client_id' => 'x', 'kind' => 'fee', 'name' => 'Secret', 'amount_cents' => 1]);
        Livewire::test('pages::ledger.perks')->call('show', $other->id)->assertDontSee('Secret');
        Livewire::withQueryParams(['perk' => $uber->id])->test('pages::ledger.perks')->assertSet('perkId', $uber->id)->assertSee('I used this one already');
    }
}
