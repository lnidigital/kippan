<?php

namespace Tests\Feature\Api\V1;

use App\Models\Organization;
use App\Models\User;
use App\Notifications\MentionedInComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CommentApiTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, User} */
    private function couple(): array
    {
        $seong = User::factory()->create(['name' => 'Seong Bae']);
        $jane = User::factory()->create(['name' => 'Jane Kim']);
        $seong->organization()->users()->attach($jane->id, ['role' => Organization::MEMBER]);

        $account = $seong->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        $seong->transactions()->create(['client_id' => 'txn-1', 'date' => '2026-12-05', 'account_id' => $account->id,
            'amount_cents' => -14218, 'kind' => 'expense', 'note' => 'Costco']);

        return [$seong, $jane];
    }

    public function test_comments_mentions_and_needs_a_look_through_the_api(): void
    {
        Notification::fake();
        [$seong, $jane] = $this->couple();
        $shared = (string) $seong->organization()->id;
        Sanctum::actingAs($seong);

        $this->getJson('/api/v1/transactions/txn-1/comments')->assertOk()
            ->assertJsonPath('data', [])->assertJsonPath('needs_look', null)
            ->assertJsonPath('people.0.name', 'Jane Kim');

        $this->postJson('/api/v1/transactions/txn-1/comments', ['body' => '@Jane what was this?'])->assertCreated()
            ->assertJsonPath('data.mine', true)->assertJsonPath('emailed', ['Jane Kim'])
            ->assertJsonPath('needs_look.asked_by', 'Seong Bae');
        Notification::assertSentTo($jane, MentionedInComment::class);

        // Jane, on her phone, working in the shared organization.
        Sanctum::actingAs($jane);
        $headers = ['X-Kippan-Organization' => $shared];
        $this->getJson('/api/v1/needs-look', $headers)->assertOk()
            ->assertJsonPath('data.0.transaction_id', 'txn-1')
            ->assertJsonPath('data.0.mine', false)
            ->assertJsonPath('data.0.last_comment.author', 'Seong Bae');

        $reply = $this->postJson('/api/v1/transactions/txn-1/comments', ['body' => 'Party supplies'], $headers)
            ->assertCreated()->assertJsonPath('needs_look', null)->json('data.id');
        $this->getJson('/api/v1/needs-look', $headers)->assertJsonCount(0, 'data');

        // Seong can't delete Jane's comment; Jane can.
        Sanctum::actingAs($seong);
        $this->deleteJson("/api/v1/comments/{$reply}")->assertNoContent();
        $this->assertDatabaseHas('transaction_comments', ['id' => $reply]);
        Sanctum::actingAs($jane);
        $this->deleteJson("/api/v1/comments/{$reply}", [], $headers)->assertNoContent();
        $this->assertDatabaseMissing('transaction_comments', ['id' => $reply]);

        $this->putJson('/api/v1/transactions/txn-1/needs-look', ['needs_look' => true], $headers)->assertOk()
            ->assertJsonPath('needs_look.mine', true);

        // Not in the organization: no access.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/transactions/txn-1/comments')->assertNotFound();
    }

    public function test_creating_an_organization_from_the_app_leaves_the_web_choice_alone(): void
    {
        $user = User::factory()->create();
        $personal = $user->organization();
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/v1/organizations', ['name' => 'Family'])->assertCreated()
            ->assertJsonPath('data.name', 'Family')->assertJsonPath('data.role', 'owner')->json('data.id');

        $this->assertSame($personal->id, $user->refresh()->current_organization_id);
        $this->getJson('/api/v1/categories', ['X-Kippan-Organization' => (string) $id])->assertOk()->assertJsonCount(11, 'data');
        $this->postJson('/api/v1/organizations', ['name' => ''])->assertUnprocessable();
    }

    public function test_closing_a_notice_is_remembered_for_web_and_app(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/user')->assertJsonPath('data.dismissed_notices', []);
        $this->postJson('/api/v1/user/notices', ['notice' => 'today.no-budget'])->assertOk();
        $this->getJson('/api/v1/user')->assertJsonPath('data.dismissed_notices', ['today.no-budget']);
        $this->assertTrue($user->refresh()->hasDismissed('today.no-budget'));
    }
}
