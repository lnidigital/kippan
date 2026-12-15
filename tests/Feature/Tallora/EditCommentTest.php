<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\PostBillComment;
use App\Actions\Tallora\PostComment;
use App\Actions\Tallora\PostPerkComment;
use App\Enums\Cadence;
use App\Models\Organization;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\MentionedInComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class EditCommentTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, User, User, Organization, Transaction} */
    private function household(): array
    {
        $seong = User::factory()->create(['name' => 'Seong Bae']);
        $jamie = User::factory()->create(['name' => 'Jamie Bae']);
        $mina = User::factory()->create(['name' => 'Mina Park']);
        $shared = $seong->organization();
        foreach ([$jamie, $mina] as $member) {
            $shared->users()->attach($member->id, ['role' => Organization::MEMBER]);
            $member->switchOrganization($shared);
        }
        $account = $seong->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        $entry = $seong->transactions()->create(['client_id' => 'txn-1', 'date' => '2026-12-05', 'account_id' => $account->id, 'amount_cents' => -14218, 'kind' => 'expense', 'note' => 'Costco']);

        return [$seong, $jamie, $mina, $shared, $entry];
    }

    public function test_you_can_edit_your_own_comment_in_the_entry_window(): void
    {
        [$seong, $jamie, , , $entry] = $this->household();
        [$mine] = app(PostComment::class)->handle($seong, $entry, 'Was this groceries?');
        [$theirs] = app(PostComment::class)->handle($jamie, $entry, 'Yes, mostly.');
        $this->travel(1)->minute();
        $this->actingAs($seong);

        Livewire::test('ledger.entry-form')->call('open', 'txn-1')
            ->assertSeeHtml('data-test="entry-comment-edit"')
            ->call('startEditComment', $mine->id)
            ->assertSet('editingCommentBody', 'Was this groceries?')
            ->set('editingCommentBody', 'Was this all groceries?')
            ->call('saveEditComment')
            ->assertHasNoErrors()
            ->assertSet('editingCommentId', null)
            ->assertSee('Was this all groceries?')
            ->assertSee('edited')
            // Someone else's comment can't be opened for editing.
            ->call('startEditComment', $theirs->id)
            ->assertSet('editingCommentId', null)
            // An empty comment is refused.
            ->call('startEditComment', $mine->id)
            ->set('editingCommentBody', '  ')
            ->call('saveEditComment')
            ->assertHasErrors('editingCommentBody');

        $this->assertSame('Yes, mostly.', $theirs->fresh()->body);
    }

    public function test_only_people_newly_mentioned_by_an_edit_are_told(): void
    {
        Notification::fake();
        [$seong, $jamie, $mina, , $entry] = $this->household();
        [$comment] = app(PostComment::class)->handle($seong, $entry, '@Jamie Bae is this ours?');
        Notification::fake();

        $this->actingAs($seong);
        Livewire::test('ledger.entry-form')->call('open', 'txn-1')
            ->call('startEditComment', $comment->id)
            ->set('editingCommentBody', '@Jamie Bae @Mina Park is this ours?')
            ->call('saveEditComment');

        Notification::assertSentTo($mina, MentionedInComment::class);
        Notification::assertNotSentTo($jamie, MentionedInComment::class);
    }

    public function test_the_app_can_edit_comments_on_entries_bills_and_perks(): void
    {
        [$seong, $jamie, , $shared, $entry] = $this->household();
        $rule = $seong->billRules()->create(['client_id' => 'bill-1', 'name' => 'Netflix', 'amount_cents' => -1599, 'account_id' => $entry->account_id, 'cadence' => Cadence::Monthly, 'anchor_day' => 9, 'starts_on' => '2026-01-09']);
        $perk = $shared->cardPerks()->create(['account_client_id' => 'acc-1', 'kind' => 'credit', 'name' => 'Streaming credit', 'amount_cents' => 1500, 'cadence' => 'monthly', 'merchant' => 'Netflix']);
        [$onEntry] = app(PostComment::class)->handle($seong, $entry, 'one');
        [$onBill] = app(PostBillComment::class)->handle($seong, $rule, 'two');
        [$onPerk] = app(PostPerkComment::class)->handle($seong, $perk, 'three');
        $this->travel(1)->minute();

        Sanctum::actingAs($seong);
        $this->putJson("/api/v1/comments/{$onEntry->id}", ['body' => 'one, edited'])->assertOk()->assertJsonPath('data.body', 'one, edited')->assertJsonPath('data.edited', true);
        $this->putJson("/api/v1/bill-comments/{$onBill->id}", ['body' => 'two, edited'])->assertOk()->assertJsonPath('data.body', 'two, edited');
        $this->putJson("/api/v1/card-perk-comments/{$onPerk->id}", ['body' => 'three, edited'])->assertOk()->assertJsonPath('data.body', 'three, edited');
        $this->putJson("/api/v1/comments/{$onEntry->id}", ['body' => ''])->assertUnprocessable();

        // Not yours: not found.
        Sanctum::actingAs($jamie);
        $this->putJson("/api/v1/comments/{$onEntry->id}", ['body' => 'hijacked'])->assertNotFound();
        $this->assertSame('one, edited', $onEntry->fresh()->body);
    }
}
