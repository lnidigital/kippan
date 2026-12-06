<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\UpsertAccount;
use App\Actions\Tallora\UpsertBillRule;
use App\Actions\Tallora\UpsertCategory;
use App\Models\User;
use App\Tallora\Recurring\RecurringFinder;
use App\Tallora\Recurring\Suggestion;
use App\Tallora\Today;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Spotting repeating charges in a card's imported entries, on Monday 7 Dec 2026.
 */
class RecurringSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['period_start_day' => 1]);
        $this->user->forceFill(['timezone' => 'UTC'])->save();
        (new UpsertAccount)->handle($this->user, 'acc-card', ['name' => 'Chase Freedom', 'kind' => 'card', 'openingCents' => 0]);
        (new UpsertAccount)->handle($this->user, 'acc-chk', ['name' => 'Checking', 'kind' => 'checking', 'openingCents' => 0]);
        (new UpsertCategory)->handle($this->user, 'cat-subs', ['name' => 'Subscriptions', 'hueIndex' => 3, 'isIncome' => false]);
        (new UpsertCategory)->handle($this->user, 'cat-pay', ['name' => 'Salary', 'hueIndex' => 11, 'isIncome' => true]);

        // A price rise on the last charge.
        $this->charges('NETFLIX.COM', [['2026-08-03', -1399], ['2026-09-03', -1399], ['2026-10-03', -1399], ['2026-11-03', -1399], ['2026-12-03', -1549]], 'cat-subs');
        // Weekly, every Monday.
        $this->charges('PLANET FITNESS 0042', [['2026-11-09', -1000], ['2026-11-16', -1000], ['2026-11-23', -1000], ['2026-11-30', -1000], ['2026-12-07', -1000]]);
        // Monthly-ish, but nothing like the same amount: shopping, not a bill.
        $this->charges('WHOLEFDS MKT 10234', [['2026-09-20', -8210], ['2026-10-20', -4000], ['2026-11-20', -12000]]);
        // Stopped in August.
        $this->charges('HULU 877-8244858', [['2026-06-10', -799], ['2026-07-10', -799], ['2026-08-10', -799]]);
        // Pay, on the 15th or the working day before.
        $this->charges('ACME PAYROLL', [['2026-09-15', 250000], ['2026-10-15', 250000], ['2026-11-13', 250000]], 'cat-pay', 'acc-chk', 'income');
        // Already a rule, at last year's price.
        (new UpsertBillRule)->handle($this->user, 'bill-spotify', [
            'name' => 'Spotify', 'amountCents' => -999, 'accountId' => 'acc-card', 'categoryId' => 'cat-subs',
            'cadence' => 'monthly', 'anchorDay' => 12, 'startsOn' => '2026-01-01',
        ]);
        $this->charges('SPOTIFY USA 1234', [['2026-09-12', -1199], ['2026-10-12', -1199], ['2026-11-12', -1199]], 'cat-subs');

        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(12, 0));
        $this->actingAs($this->user);
    }

    /**
     * @param  list<array{0: string, 1: int}>  $rows
     */
    private function charges(string $note, array $rows, ?string $category = null, string $account = 'acc-card', string $kind = 'expense'): void
    {
        foreach ($rows as [$date, $cents]) {
            $this->user->transactions()->create([
                'client_id' => 'txn-test-'.(++$this->n),
                'date' => $date,
                'account_id' => $this->user->accounts()->where('client_id', $account)->value('id'),
                'amount_cents' => $cents,
                'kind' => $kind,
                'category_id' => $category ? $this->user->categories()->where('client_id', $category)->value('id') : null,
                'note' => $note,
            ]);
        }
    }

    /**
     * @return array<string, Suggestion>
     */
    private function found(): array
    {
        $dismissed = $this->user->recurringDismissals()->pluck('key')->all();

        return collect((new RecurringFinder(Today::ledger($this->user), $dismissed))->find())->keyBy('name')->all();
    }

    public function test_steady_charges_are_found_and_shopping_and_stopped_ones_are_not(): void
    {
        $found = $this->found();

        $this->assertEqualsCanonicalizing(['Netflix.com', 'Planet Fitness', 'Acme Payroll', 'Spotify'], array_keys($found));

        $netflix = $found['Netflix.com'];
        $this->assertSame([Suggestion::NEW, 'monthly', 3, -1549, -1399, 5], [$netflix->kind, $netflix->cadence->value, $netflix->anchorDay, $netflix->amountCents, $netflix->previousCents, $netflix->count]);
        $this->assertSame(['cat-subs', '2027-01-03'], [$netflix->categoryId, $netflix->nextDate?->format('Y-m-d')]);

        $gym = $found['Planet Fitness'];
        $this->assertSame(['weekly', 1, null], [$gym->cadence->value, $gym->anchorDay, $gym->previousCents]);

        // The 15th twice and the 13th once: the usual day wins.
        $pay = $found['Acme Payroll'];
        $this->assertSame(['monthly', 15, 250000, 'acc-chk'], [$pay->cadence->value, $pay->anchorDay, $pay->amountCents, $pay->accountId]);

        $spotify = $found['Spotify'];
        $this->assertSame([Suggestion::PRICE, 'bill-spotify', -999, -1199], [$spotify->kind, $spotify->ruleId, $spotify->previousCents, $spotify->amountCents]);
    }

    public function test_a_suggestion_is_added_as_a_rule_from_the_recurring_page(): void
    {
        $key = $this->found()['Netflix.com']->key;

        Livewire::test('pages::settings.recurring')
            ->assertSee('Found in your entries')
            ->assertSee('Netflix.com')
            ->assertSee('Monthly on the 3rd')
            ->assertSee('was $13.99')
            ->call('acceptSuggestion', $key)
            ->assertDispatched('ledger-changed');

        $rule = $this->user->billRules()->where('name', 'Netflix.com')->sole();
        $this->assertSame([-1549, 'monthly', 3, '2026-12-04'], [$rule->amount_cents, $rule->cadence->value, $rule->anchor_day, $rule->starts_on->toDateString()]);
        $this->assertSame('cat-subs', $rule->category?->client_id);

        $this->assertArrayNotHasKey('Netflix.com', $this->found());
    }

    public function test_a_rule_at_an_old_price_is_updated(): void
    {
        Livewire::test('pages::settings.recurring')
            ->assertSee('Price changed')
            ->assertSee('Your rule says $9.99')
            ->call('acceptSuggestion', $this->found()['Spotify']->key);

        $this->assertSame(-1199, $this->user->billRules()->where('client_id', 'bill-spotify')->value('amount_cents'));
        $this->assertArrayNotHasKey('Spotify', $this->found());
    }

    public function test_a_dismissed_suggestion_stays_dismissed(): void
    {
        Livewire::test('pages::settings.recurring')->call('dismissSuggestion', $this->found()['Planet Fitness']->key);

        $this->assertArrayNotHasKey('Planet Fitness', $this->found());
        Livewire::test('pages::settings.recurring')->assertDontSee('Planet Fitness');
    }

    public function test_the_import_page_points_to_what_was_found(): void
    {
        Livewire::test('pages::settings.import')->assertSee('Kippan spotted 4 charges that repeat')->assertSee('Review them');
    }

    public function test_rule_names_are_tidied_from_bank_descriptions(): void
    {
        $this->assertSame('Netflix.com', RecurringFinder::nameFrom('NETFLIX.COM'));
        $this->assertSame('Spotify Usa', RecurringFinder::nameFrom('SPOTIFY USA 1234'));
        $this->assertSame('Amazon Prime', RecurringFinder::nameFrom('AMAZON PRIME*AB12C'));
    }
}
