<?php

namespace Tests\Feature\Tallora;

use App\Models\Organization;
use App\Models\User;
use App\Notifications\Channels\PushChannel;
use App\Notifications\MentionedInComment;
use App\Tallora\Mentions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class MentionsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, User, User} Owner Seong, members Jane Kim and Jane Park, sharing one ledger. */
    public function test_mentions_land_on_the_notifications_page_with_a_red_dot_until_seen(): void
    {
        [$seong, $kim] = $this->household();
        $this->actingAs($seong);
        Livewire::test('ledger.entry-form')->call('open', 'txn-1')->set('comment', '@Jane Kim is this ours?')->call('addComment');

        $this->actingAs($kim);
        $this->get(route('today'))->assertSee('data-test="nav-notifications-dot"', false);

        Livewire::test('pages::ledger.notifications')
            ->assertSee('Seong Bae')
            ->assertSee('mentioned you on an entry')
            ->assertSee('is this ours?')
            ->assertSee('Costco')
            ->assertSeeHtml('data-test="notification-new"')
            ->assertSeeHtml('href="'.route('entries.show', [$seong->organization()->id, 'txn-1']).'"');

        // Seen: the dot goes, the notification stays.
        $this->get(route('today'))->assertDontSee('data-test="nav-notifications-dot"', false);
        $this->assertSame(1, $kim->notifications()->count());

        Livewire::test('pages::ledger.notifications')->call('clearAll')->assertSee('Nothing yet');
        $this->assertSame(0, $kim->notifications()->count());
    }

    private function household(): array
    {
        $seong = User::factory()->create(['name' => 'Seong Bae']);
        $kim = User::factory()->create(['name' => 'Jane Kim']);
        $park = User::factory()->create(['name' => 'Mina Park']);
        $shared = $seong->organization();

        foreach ([$kim, $park] as $member) {
            $shared->users()->attach($member->id, ['role' => Organization::MEMBER]);
            $member->switchOrganization($shared);
        }

        $account = $seong->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        $seong->transactions()->create(['client_id' => 'txn-1', 'date' => '2026-12-05', 'account_id' => $account->id,
            'amount_cents' => -14218, 'kind' => 'expense', 'note' => 'Costco']);

        return [$seong, $kim, $park];
    }

    public function test_mentions_match_full_names_and_unique_first_names(): void
    {
        [$seong, $kim, $park] = $this->household();
        $people = collect([$seong, $kim, $park]);
        $names = fn (string $body) => Mentions::in($body, $people)->pluck('name')->all();

        $this->assertSame(['Jane Kim'], $names('@Jane Kim what was this?'));
        $this->assertSame(['Mina Park'], $names('@mina, was this you?'));
        $this->assertSame(['Jane Kim', 'Mina Park'], $names('@Jane, @Mina Park'));
        $this->assertSame([], $names('email jane@example.com, or @Janet'));

        $html = (string) Mentions::highlight('<b>hi</b> @Jane Kim', $people);
        $this->assertStringContainsString('&lt;b&gt;', $html);
        $this->assertStringContainsString('data-test="mention">@Jane Kim</span>', $html);
    }

    public function test_only_the_mentioned_person_is_emailed_and_the_entry_needs_a_look(): void
    {
        Notification::fake();
        [$seong, $kim, $park] = $this->household();
        $this->actingAs($seong);

        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-1')
            ->set('comment', '@Jane what was this for?')
            ->call('addComment')
            ->assertHasNoErrors();

        Notification::assertSentTo($kim, MentionedInComment::class, function (MentionedInComment $n) use ($kim) {
            $mail = $n->toMail($kim);

            return str_contains($mail->subject, 'Seong Bae asked you about Costco')
                && str_contains($mail->actionUrl, '/entries/');
        });
        Notification::assertNotSentTo($park, MentionedInComment::class);
        Notification::assertNotSentTo($seong, MentionedInComment::class);

        $txn = $seong->transactions()->where('client_id', 'txn-1')->sole();
        $this->assertSame($seong->id, $txn->needs_look_by);

        // Everyone in the organization sees it on Today.
        $this->actingAs($park)->get(route('today'))->assertSee('Needs a look')->assertSee('Costco');

        // A comment with no mention, from someone else, answers it.
        $this->actingAs($kim);
        Livewire::test('ledger.entry-form')->call('open', 'txn-1')->set('comment', 'Birthday party supplies')->call('addComment');
        $this->assertNull($txn->refresh()->needs_look_at);
        $this->get(route('today'))->assertDontSee('Needs a look');
        Notification::assertCount(1);
    }

    public function test_no_email_for_someone_who_turned_them_off_or_a_comment_without_mentions(): void
    {
        Notification::fake();
        [$seong, $kim] = $this->household();
        $kim->forceFill(['mention_emails' => false])->save();
        $this->actingAs($seong);

        Livewire::test('ledger.entry-form')->call('open', 'txn-1')->set('comment', 'Note to self')->call('addComment');
        $this->assertNull($seong->transactions()->sole()->needs_look_at);

        Livewire::test('ledger.entry-form')->call('open', 'txn-1')->set('comment', '@Jane Kim?')->call('addComment');
        // On her Notifications page, but not by email.
        Notification::assertSentTo($kim, MentionedInComment::class, fn ($n, array $channels) => $channels === ['database']);
        // Still a question on Today, even without the email.
        $this->assertNotNull($seong->transactions()->sole()->needs_look_at);
    }

    public function test_an_entry_can_be_flagged_and_cleared_by_hand(): void
    {
        [$seong] = $this->household();
        $this->actingAs($seong);

        $form = Livewire::test('ledger.entry-form')->call('open', 'txn-1')->call('toggleNeedsLook');
        $this->assertNotNull($seong->transactions()->sole()->needs_look_at);
        $form->assertSee('Mark as answered')->call('toggleNeedsLook');
        $this->assertNull($seong->transactions()->sole()->needs_look_at);
    }

    public function test_the_email_link_switches_organization_and_opens_the_entry(): void
    {
        [$seong, $kim] = $this->household();
        $shared = $seong->organization();
        $kim->createOrganization('Kim’s own');

        $this->actingAs($kim)
            ->get(route('entries.show', [$shared->id, 'txn-1']))
            ->assertRedirect(route('today', ['entry' => 'txn-1']));
        $this->assertSame($shared->id, $kim->refresh()->organization()->id);
        $this->get(route('today', ['entry' => 'txn-1']))->assertSee('open-entry', false);

        $this->actingAs(User::factory()->create())->get(route('entries.show', [$shared->id, 'txn-1']))->assertNotFound();
    }

    public function test_a_mention_is_pushed_to_the_phones_of_the_person_mentioned(): void
    {
        Notification::fake();
        [$seong, $kim] = $this->household();
        $kim->deviceTokens()->create(['device_token' => 'phone-of-kim', 'platform' => 'android']);

        // Not until Firebase is set up.
        config(['firebase.projects.app.credentials' => null]);
        $this->actingAs($seong);
        Livewire::test('ledger.entry-form')->call('open', 'txn-1')->set('comment', '@Jane what was this for?')->call('addComment');
        Notification::assertSentTo($kim, MentionedInComment::class, fn (MentionedInComment $n, array $channels) => ! in_array(PushChannel::class, $channels, true));

        config(['firebase.projects.app.credentials' => '{"type":"service_account"}']);
        Livewire::test('ledger.entry-form')->call('open', 'txn-1')->set('comment', '@Jane and this?')->call('addComment');
        Notification::assertSentTo($kim, MentionedInComment::class, function (MentionedInComment $n, array $channels) use ($kim, $seong) {
            if (! in_array(PushChannel::class, $channels, true)) {
                return false;
            }
            $push = $n->toFcm($kim);

            return $push->notification->title === 'Seong Bae asked you about Costco'
                && $push->notification->body === '@Jane and this?'
                && $push->data === ['kind' => 'entry-mention', 'organization_id' => (string) $seong->organization()->id, 'entry_id' => 'txn-1', 'sender_id' => (string) $seong->id, 'sender_name' => $seong->name, 'sender_avatar' => ''];
        });
    }
}
