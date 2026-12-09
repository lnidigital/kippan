<?php

namespace Tests\Feature\Tallora;

use App\Enums\Cadence;
use App\Models\User;
use App\Tallora\Today;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class HiddenCategoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-09 12:00:00');
        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $card = $this->user->accounts()->create(['client_id' => 'acc-card', 'name' => 'Visa', 'kind' => 'card', 'opening_cents' => 0]);
        $food = $this->user->categories()->create(['client_id' => 'cat-food', 'name' => 'Eating out', 'hue_index' => 1]);
        $biz = $this->user->categories()->create(['client_id' => 'cat-biz', 'name' => 'Business', 'hue_index' => 2]);

        foreach ([['txn-1', 'Lunch with family', -4000, $food], ['txn-2', 'Client software', -25000, $biz]] as [$id, $note, $cents, $cat]) {
            $this->user->transactions()->create(['client_id' => $id, 'date' => '2026-12-08', 'account_id' => $card->id,
                'amount_cents' => $cents, 'kind' => 'expense', 'note' => $note, 'category_id' => $cat->id]);
        }
        $this->user->envelopes()->create(['client_id' => 'env-biz', 'category_id' => $biz->id, 'budget_cents' => 100000]);
        $this->user->billRules()->create(['client_id' => 'bill-biz', 'name' => 'Hosting', 'amount_cents' => -5000,
            'account_id' => $card->id, 'cadence' => Cadence::Monthly, 'anchor_day' => 20, 'starts_on' => '2026-01-20', 'category_id' => $biz->id]);
    }

    private function hide(): void
    {
        Livewire::test('pages::settings.categories')
            ->call('edit', 'cat-biz')
            ->assertSet('hidden', false)
            ->set('hidden', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSeeHtml('data-test="category-hidden-badge"');
    }

    public function test_a_hidden_category_is_left_out_of_every_total(): void
    {
        $before = Today::ledger($this->user);
        $this->assertSame(-29000, $before->totalBalance());

        $this->hide();
        $this->assertTrue((bool) $this->user->categories()->where('client_id', 'cat-biz')->value('hidden'));

        $ledger = Today::ledger($this->user);
        $this->assertSame(-4000, $ledger->totalBalance());
        $this->assertSame(['txn-1'], array_map(fn ($t) => $t->id, $ledger->txns()));
        $this->assertSame([], $ledger->envelopeStates(), 'its budget is left out');
        $this->assertSame([], $ledger->upcoming(), 'its recurring bill is left out');
        $this->assertSame(4000, $ledger->spentIn($ledger->period()));

        // Still all there for the screens that manage everything.
        $this->assertSame(-29000, Today::ledger($this->user, withHidden: true)->totalBalance());
    }

    public function test_the_screens_leave_it_out_until_asked_for_by_category(): void
    {
        $this->hide();

        Livewire::test('pages::ledger.today')->assertDontSee('Hosting');
        Livewire::test('pages::ledger.activity')
            ->assertSee('Lunch with family')
            ->assertDontSee('Client software')
            ->assertSee('Business · hidden')
            ->set('categoryId', 'cat-biz')
            ->assertSee('Client software')
            ->assertDontSee('Lunch with family');
        Livewire::test('pages::ledger.insights')->assertSee('$40.00')->assertDontSee('$250.00');

        // The entry still opens, and Recurring still lists its rule.
        Livewire::test('ledger.entry-form')->call('open', 'txn-2')->assertSee('Client software');
        Livewire::test('pages::settings.recurring')->assertSee('Hosting');
    }

    public function test_the_app_reads_and_keeps_the_flag(): void
    {
        $this->hide();
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonFragment(['id' => 'cat-biz', 'hidden' => true]);

        // An app that does not know the flag yet does not unhide it by saving.
        $this->putJson('/api/v1/categories/cat-biz', ['name' => 'Business costs', 'hueIndex' => 2])->assertSuccessful();
        $this->assertTrue((bool) $this->user->categories()->where('client_id', 'cat-biz')->value('hidden'));

        $this->putJson('/api/v1/categories/cat-biz', ['name' => 'Business costs', 'hueIndex' => 2, 'hidden' => false])->assertSuccessful();
        $this->assertFalse((bool) $this->user->categories()->where('client_id', 'cat-biz')->value('hidden'));
    }

    public function test_a_category_has_a_description_on_the_web_and_in_the_api(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test('pages::settings.categories')
            ->call('create')
            ->set('name', 'Groceries plus')
            ->set('description', '  Supermarket, not eating out  ')
            ->call('save')
            ->assertHasNoErrors();

        $category = $user->categories()->where('name', 'Groceries plus')->sole();
        $this->assertSame('Supermarket, not eating out', $category->description);
        $this->get(route('ledger.categories'))->assertSee('Supermarket, not eating out');
        $this->getJson('/api/v1/categories')->assertJsonFragment(['description' => 'Supermarket, not eating out']);

        // An older app that does not send it leaves it alone; sending it blank clears it.
        $base = ['id' => $category->client_id, 'name' => 'Groceries plus', 'hueIndex' => 1];
        $this->putJson('/api/v1/categories/'.$category->client_id, $base)->assertSuccessful();
        $this->assertSame('Supermarket, not eating out', $category->fresh()->description);
        $this->putJson('/api/v1/categories/'.$category->client_id, [...$base, 'description' => ''])->assertSuccessful();
        $this->assertNull($category->fresh()->description);
    }
}
