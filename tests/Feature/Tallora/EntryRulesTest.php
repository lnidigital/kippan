<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\UpsertAccount;
use App\Actions\Tallora\UpsertCategory;
use App\Models\EntryRule;
use App\Models\Organization;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class EntryRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 12:00:00');
        $this->user = User::factory()->create(['timezone' => 'UTC']);
        (new UpsertAccount)->handle($this->user, 'acc-card', ['name' => 'Card', 'kind' => 'card', 'openingCents' => 0]);
        (new UpsertAccount)->handle($this->user, 'acc-chk', ['name' => 'Checking', 'kind' => 'checking', 'openingCents' => 0]);
        (new UpsertCategory)->handle($this->user, 'cat-eat', ['name' => 'Eating out', 'hueIndex' => 0, 'isIncome' => false]);
        (new UpsertCategory)->handle($this->user, 'cat-shop', ['name' => 'Shopping', 'hueIndex' => 1, 'isIncome' => false]);
        (new UpsertCategory)->handle($this->user, 'cat-pay', ['name' => 'Salary', 'hueIndex' => 2, 'isIncome' => true]);
        $this->actingAs($this->user);
    }

    private function entry(string $id, string $note, int $cents, string $account = 'acc-card', ?string $category = null): Transaction
    {
        return $this->user->transactions()->create([
            'client_id' => $id, 'date' => '2026-12-10', 'note' => $note, 'amount_cents' => $cents,
            'kind' => $cents < 0 ? 'expense' : 'income',
            'account_id' => $this->user->accounts()->where('client_id', $account)->value('id'),
            'category_id' => $category ? $this->user->categories()->where('client_id', $category)->value('id') : null,
        ]);
    }

    public function test_matching_ignores_case_and_honours_account_and_direction(): void
    {
        $rule = new EntryRule(['match' => 'starts_with', 'pattern' => 'sq *', 'direction' => 'out']);
        $this->assertTrue($rule->matches(['SQ  *BLUE BOTTLE'], 1, -500));
        $this->assertFalse($rule->matches(['SQ *BLUE BOTTLE'], 1, 500));
        $this->assertFalse($rule->matches(['PAYPAL SQ *'], 1, -500));

        $rule->match = 'contains';
        $this->assertTrue($rule->matches(['Coffee', 'PAYPAL SQ *X'], 1, -500));
        $rule->account_id = 2;
        $this->assertFalse($rule->matches(['SQ *X'], 1, -500));
    }

    public function test_rules_are_written_previewed_ordered_and_applied_to_existing_entries(): void
    {
        $this->entry('t1', 'SQ *BLUE BOTTLE', -550);
        $this->entry('t2', 'SQ *TARTINE', -1200, category: 'cat-shop'); // picked by hand: stays
        $this->entry('t3', 'AMAZON MKTP', -3000);
        $this->entry('t4', 'ACME PAYROLL', 400000, 'acc-chk');

        $page = Livewire::test('pages::settings.rules')
            ->call('create')
            ->set('match', 'starts_with')->set('pattern', 'sq *')
            ->assertSee('Matches 2 entries you have now.')
            ->set('categoryId', 'cat-eat')->set('tagsText', '#Coffee, treats')
            ->call('save')->assertHasNoErrors();

        // Income category on a spending rule is refused.
        $page->call('create')->set('pattern', 'acme')->set('direction', 'out')->set('categoryId', 'cat-pay')
            ->call('save')->assertHasErrors('categoryId');
        $page->set('direction', 'in')->call('save')->assertHasNoErrors();

        // Neither a category nor a tag.
        $page->call('create')->set('pattern', 'amazon')->call('save')->assertHasErrors('categoryId');
        $page->set('tagsText', 'online')->call('save')->assertHasNoErrors();

        $rules = Organization::find($this->user->current_organization_id)->entryRules()->get();
        $this->assertSame(['sq *', 'acme', 'amazon'], $rules->pluck('pattern')->all());
        $this->assertSame(['coffee', 'treats'], $rules[0]->tags);
        $page->call('move', $rules[2]->id, -1);
        $this->assertSame(['sq *', 'amazon', 'acme'], Organization::find($this->user->current_organization_id)->entryRules()->pluck('pattern')->all());

        $page->call('applyToExisting')->assertDispatched('ledger-changed');

        $fresh = fn (string $id) => Transaction::where('client_id', $id)->with('category', 'tags')->sole();
        $this->assertSame('Eating out', $fresh('t1')->category->name);
        $this->assertSame(['coffee', 'treats'], $fresh('t1')->tags->pluck('name')->sort()->values()->all());
        $this->assertSame('Shopping', $fresh('t2')->category->name);
        $this->assertSame(['coffee', 'treats'], $fresh('t2')->tags->pluck('name')->sort()->values()->all());
        $this->assertNull($fresh('t3')->category);
        $this->assertSame(['online'], $fresh('t3')->tags->pluck('name')->all());
        $this->assertSame('Salary', $fresh('t4')->category->name);

        // Running again adds nothing twice.
        $page->call('applyToExisting');
        $this->assertCount(2, $fresh('t1')->tags);
    }

    public function test_rules_categorize_and_tag_imported_rows(): void
    {
        $org = Organization::find($this->user->current_organization_id);
        $org->entryRules()->create(['match' => 'contains', 'pattern' => 'blue bottle', 'direction' => 'any',
            'category_id' => $this->user->categories()->where('client_id', 'cat-eat')->value('id'), 'tags' => ['coffee']]);

        $csv = "Transaction Date,Post Date,Description,Category,Type,Amount,Memo\n12/09/2026,12/10/2026,SQ *BLUE BOTTLE OAKLAND,Shopping,Sale,-6.50,\n";
        $page = Livewire::test('pages::settings.import')->set('accountId', 'acc-card')
            ->set('file', UploadedFile::fake()->createWithContent('Chase.csv', $csv));
        $page->assertSet('step', 'layout')->call('review');

        $row = collect($page->get('rows'))->sole();
        $this->assertSame('cat-eat', $row['categoryId']); // the rule beats the bank's "Shopping"

        $page->call('import');
        $entry = Transaction::where('note', 'SQ *BLUE BOTTLE OAKLAND')->with('category', 'tags')->sole();
        $this->assertSame('Eating out', $entry->category->name);
        $this->assertSame(['coffee'], $entry->tags->pluck('name')->all());
    }

    public function test_rules_belong_to_their_organization(): void
    {
        $other = User::factory()->create();
        $rule = Organization::find($other->current_organization_id)->entryRules()->create(['match' => 'contains', 'pattern' => 'x', 'direction' => 'any', 'tags' => ['x']]);

        Livewire::test('pages::settings.rules')->assertDontSee('Description contains “x”');
        $this->expectException(ModelNotFoundException::class);
        Livewire::test('pages::settings.rules')->call('edit', $rule->id);
    }
}
