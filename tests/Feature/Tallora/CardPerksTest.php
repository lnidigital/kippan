<?php

namespace Tests\Feature\Tallora;

use App\Models\CardPerk;
use App\Models\User;
use App\Notifications\MentionedOnPerk;
use App\Tallora\Perks\BenefitsPage;
use App\Tallora\Perks\BenefitsReader;
use App\Tallora\Perks\CreditTracker;
use App\Tallora\Perks\PerksReadFailed;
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

    public function test_read_benefits_shows_drafts_and_saves_only_the_ticked_ones(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $this->app->instance(BenefitsReader::class, new class extends BenefitsReader
        {
            public ?string $seen = null;

            protected function ask(string $system, string $user): array
            {
                $this->seen = $user;

                return ['card' => 'Platinum Card', 'perks' => [
                    ['kind' => 'credit', 'name' => 'Uber Cash', 'rate_percent' => null, 'category' => null, 'amount' => 15, 'cadence' => 'monthly', 'merchant' => 'Uber', 'month' => null, 'notes' => null],
                    ['kind' => 'reward', 'name' => '5X on flights', 'rate_percent' => 5, 'category' => 'travel', 'amount' => null, 'cadence' => null, 'merchant' => null, 'month' => null, 'notes' => 'points'],
                    ['kind' => 'fee', 'name' => 'Annual fee', 'rate_percent' => null, 'category' => null, 'amount' => 695, 'cadence' => null, 'merchant' => null, 'month' => null, 'notes' => null],
                    ['kind' => 'credit', 'name' => 'No amount', 'rate_percent' => null, 'category' => null, 'amount' => null, 'cadence' => 'monthly', 'merchant' => null, 'month' => null, 'notes' => null],
                    ['kind' => 'lounge', 'name' => 'Centurion', 'rate_percent' => null, 'category' => null, 'amount' => null, 'cadence' => null, 'merchant' => null, 'month' => null, 'notes' => null],
                ]];
            }
        });

        Livewire::test('pages::settings.perks')
            ->call('startReading', 'acc-amex')
            ->set('pasted', str_repeat('The Platinum Card benefits. ', 5))
            ->call('readText')
            ->assertSet('readError', null)
            ->assertSet('readCard', 'Platinum Card')
            ->assertCount('drafts', 3)          // incomplete and unknown kinds dropped
            ->assertSet('picked', [0, 1, 2])
            ->assertSee('5% · Travel')          // category matched case-insensitively
            ->set('picked', [0, 1])             // leave the fee out
            ->call('saveDrafts');

        $this->assertSame(['5X on flights', 'Uber Cash'], CardPerk::orderBy('name')->pluck('name')->all());
        $this->assertSame('cat-travel', CardPerk::where('kind', 'reward')->value('category_client_id'));
        $this->assertSame(1500, CardPerk::where('kind', 'credit')->value('amount_cents'));
    }

    public function test_reading_explains_what_went_wrong(): void
    {
        config(['services.anthropic.key' => '']);

        Livewire::test('pages::settings.perks')
            ->call('startReading', 'acc-amex')
            ->assertSeeHtml('data-test="read-unavailable"')
            ->set('pasted', str_repeat('Benefits text. ', 10))
            ->call('readText')
            ->assertSet('drafts', [])
            ->assertSee('not set up on this server');
    }

    public function test_links_only_reach_public_web_pages(): void
    {
        foreach (['http://127.0.0.1/', 'http://localhost/', 'http://10.0.0.5/', 'http://169.254.169.254/latest/meta-data', 'ftp://example.com/', 'https://user:pw@example.com/', 'https://example.com:8080/'] as $url) {
            try {
                BenefitsPage::checkedTarget($url);
                $this->fail("{$url} was allowed");
            } catch (PerksReadFailed) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_sign_in_page_or_an_empty_one_asks_for_pasted_text(): void
    {
        $page = new class extends BenefitsPage
        {
            public string $html = '';

            protected function fetch(string $url): string
            {
                return $this->html;
            }
        };

        $page->html = '<html><body><h1>Log in to your account</h1><form><input type="password"></form></body></html>';
        try {
            $page->text('https://example.com/benefits');
            $this->fail('sign-in page accepted');
        } catch (PerksReadFailed $e) {
            $this->assertStringContainsString('sign in', $e->getMessage());
        }

        $page->html = '<html><body><div id="root"></div><script>render()</script></body></html>';
        try {
            $page->text('https://example.com/benefits');
            $this->fail('empty page accepted');
        } catch (PerksReadFailed $e) {
            $this->assertStringContainsString('scripts', $e->getMessage());
        }

        $page->html = '<html><body><script>x()</script><h2>Uber Cash</h2><p>'.str_repeat('Up to $15 in Uber Cash each month. ', 20).'</p></body></html>';
        $text = $page->text('https://example.com/benefits');
        $this->assertStringContainsString('Uber Cash', $text);
        $this->assertStringNotContainsString('x()', $text);
    }
}
