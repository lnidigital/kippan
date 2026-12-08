<?php

namespace Tests\Feature\Tallora;

use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WebTagsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 12:00:00');
        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $account = $this->user->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        foreach (['txn-1' => 'Lunch with client', 'txn-2' => 'Groceries run'] as $id => $note) {
            $this->user->transactions()->create(['client_id' => $id, 'date' => '2026-12-08', 'account_id' => $account->id,
                'amount_cents' => -2500, 'kind' => 'expense', 'note' => $note]);
        }
    }

    public function test_tags_are_added_in_the_details_view_and_shown_on_activity(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-1')
            ->set('tag', '  #Work ')
            ->call('addTag')
            ->set('tag', 'tax   deductible')
            ->call('addTag')
            ->set('tag', 'work')      // already on it: not added twice
            ->call('addTag')
            ->assertSet('tag', '')
            ->assertSet('viewing', true)
            ->assertSeeHtml('data-test="entry-tag"');

        $this->assertSame(['tax deductible', 'work'], $this->user->transactions()->where('client_id', 'txn-1')->sole()->tags->pluck('name')->all());

        Livewire::test('pages::ledger.activity')
            ->assertSeeHtml('data-test="row-tag"')
            ->assertSee('tax deductible')
            ->set('query', '#work')
            ->assertSee('Lunch with client')
            ->assertDontSee('Groceries run');
    }

    public function test_the_same_tag_is_shared_and_an_unused_one_goes_away(): void
    {
        foreach (['txn-1', 'txn-2'] as $id) {
            Livewire::test('ledger.entry-form')->call('open', $id)->set('tag', 'Trip Japan')->call('addTag');
        }
        $this->assertSame(1, Tag::count());

        $tag = Tag::sole();
        Livewire::test('ledger.entry-form')->call('open', 'txn-1')->call('removeTag', $tag->id);
        $this->assertSame(1, Tag::count());

        Livewire::test('ledger.entry-form')->call('open', 'txn-2')->call('removeTag', $tag->id);
        $this->assertSame(0, Tag::count());
    }

    public function test_an_empty_tag_is_refused(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-1')
            ->set('tag', '  # ')
            ->call('addTag')
            ->assertHasErrors('tag');
    }

    public function test_activity_filters_by_tag(): void
    {
        Livewire::test('ledger.entry-form')->call('open', 'txn-2')->set('tag', 'household')->call('addTag');
        // A note containing the word is not the tag: the filter must not catch it.
        $this->user->transactions()->where('client_id', 'txn-1')->update(['note' => 'Household meeting lunch']);

        Livewire::test('pages::ledger.activity')
            ->assertSeeHtml('data-test="activity-tag"')
            ->set('tag', 'household')
            ->assertSee('Groceries run')
            ->assertDontSee('Household meeting lunch')
            ->call('clearNarrowing')
            ->assertSet('tag', '')
            ->assertSee('Household meeting lunch');
    }
}
