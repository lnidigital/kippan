<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\PostBillComment;
use App\Actions\Tallora\PostComment;
use App\Actions\Tallora\PostPerkComment;
use App\Enums\Cadence;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\MentionedInComment;
use App\Notifications\MentionedOnBill;
use App\Notifications\MentionedOnPerk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class CreatorNotificationsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, User, User, Organization} */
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

        return [$seong, $jamie, $mina, $shared];
    }

    public function test_records_remember_who_added_them_from_the_app_or_the_website(): void
    {
        [$seong, $jamie, , $shared] = $this->household();
        $seong->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        $header = ['X-Kippan-Organization' => (string) $shared->id];

        Sanctum::actingAs($jamie);
        $this->putJson('/api/v1/transactions/txn-app', ['date' => '2026-12-05', 'accountId' => 'acc-1', 'amountCents' => -1200, 'kind' => 'expense', 'note' => 'Lunch'], $header)->assertSuccessful();

        $entry = $seong->organization()->transactions()->where('client_id', 'txn-app')->firstOrFail();
        $this->assertSame($jamie->id, $entry->created_by);

        // Editing it later doesn't change who added it.
        Sanctum::actingAs($seong);
        $this->putJson('/api/v1/transactions/txn-app', ['date' => '2026-12-05', 'accountId' => 'acc-1', 'amountCents' => -1500, 'kind' => 'expense', 'note' => 'Lunch'], $header)->assertSuccessful();
        $this->assertSame($jamie->id, $entry->fresh()->created_by);
    }

    public function test_a_comment_tells_whoever_added_the_entry_even_without_a_mention(): void
    {
        Notification::fake();
        [$seong, $jamie, $mina] = $this->household();
        $this->actingAs($seong);
        $account = $seong->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        $entry = $seong->transactions()->create(['client_id' => 'txn-1', 'date' => '2026-12-05', 'account_id' => $account->id, 'amount_cents' => -14218, 'kind' => 'expense', 'note' => 'Costco']);

        app(PostComment::class)->handle($jamie, $entry, 'What was this for?');
        Notification::assertSentTo($seong, MentionedInComment::class, function (MentionedInComment $n, array $channels) use ($seong) {
            return ! $n->mentioned && ! in_array('mail', $channels, true)
                && $n->toArray($seong)['kind'] === 'entry-comment';
        });
        Notification::assertNotSentTo($mina, MentionedInComment::class);

        // Mentioned as well: one notification, the mention (with its email).
        Notification::fake();
        app(PostComment::class)->handle($jamie, $entry, '@Seong Bae what was this for?');
        Notification::assertSentToTimes($seong, MentionedInComment::class, 1);
        Notification::assertSentTo($seong, MentionedInComment::class, fn (MentionedInComment $n, array $channels) => $n->mentioned && in_array('mail', $channels, true));

        // Commenting on your own entry tells nobody.
        Notification::fake();
        app(PostComment::class)->handle($seong, $entry, 'Note to self');
        Notification::assertNothingSent();

        // Someone who has left the organization isn't told.
        Notification::fake();
        $entry->forceFill(['created_by' => $mina->id])->save();
        $seong->organization()->users()->detach($mina->id);
        app(PostComment::class)->handle($jamie, $entry->fresh(), 'Anyone?');
        Notification::assertNotSentTo($mina, MentionedInComment::class);
    }

    public function test_recurring_payments_and_card_perks_tell_their_creator_too(): void
    {
        Notification::fake();
        [$seong, $jamie, , $shared] = $this->household();
        $this->actingAs($seong);
        $account = $seong->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        $rule = $seong->billRules()->create(['client_id' => 'bill-1', 'name' => 'Netflix', 'amount_cents' => -1599, 'account_id' => $account->id, 'cadence' => Cadence::Monthly, 'anchor_day' => 9, 'starts_on' => '2026-01-09']);
        $perk = $shared->cardPerks()->create(['account_client_id' => 'acc-1', 'kind' => 'credit', 'name' => 'Streaming credit', 'amount_cents' => 1500, 'cadence' => 'monthly', 'merchant' => 'Netflix']);
        $this->assertSame($seong->id, $rule->created_by);
        $this->assertSame($seong->id, $perk->created_by);

        app(PostBillComment::class)->handle($jamie, $rule, 'Still watching?');
        app(PostPerkComment::class)->handle($jamie, $perk, 'Does this cover it?');

        Notification::assertSentTo($seong, MentionedOnBill::class, fn (MentionedOnBill $n) => ! $n->mentioned && $n->toArray($seong)['kind'] === 'bill-comment');
        Notification::assertSentTo($seong, MentionedOnPerk::class, fn (MentionedOnPerk $n) => ! $n->mentioned && $n->toArray($seong)['kind'] === 'perk-comment');
    }

    public function test_the_notifications_page_says_it_was_a_comment_on_yours(): void
    {
        [$seong, $jamie] = $this->household();
        $this->actingAs($seong);
        $account = $seong->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        $entry = $seong->transactions()->create(['client_id' => 'txn-1', 'date' => '2026-12-05', 'account_id' => $account->id, 'amount_cents' => -14218, 'kind' => 'expense', 'note' => 'Costco']);

        app(PostComment::class)->handle($jamie, $entry, 'What was this for?');

        Livewire::test('pages::ledger.notifications')
            ->assertSee('Jamie Bae')
            ->assertSee('commented on your entry')
            ->assertSee('What was this for?');
    }
}
