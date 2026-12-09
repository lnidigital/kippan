<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationApiTest extends TestCase
{
    use RefreshDatabase;

    private function notify(User $user, array $data, bool $read = false): string
    {
        $id = (string) Str::uuid();
        $user->notifications()->create([
            'id' => $id,
            'type' => 'App\\Notifications\\MentionedInComment',
            'data' => $data,
            'read_at' => $read ? now() : null,
        ]);

        return $id;
    }

    public function test_the_app_lists_marks_read_removes_and_clears_notifications(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        Sanctum::actingAs($user);

        $old = $this->notify($user, ['kind' => 'entry-mention', 'author' => 'Jane', 'title' => 'Costco', 'body' => '@Seong what?', 'organization' => 'Family', 'url' => 'https://kippan.test/entries/7/txn-1']);
        $this->notify($user, ['kind' => 'perk-mention', 'author' => 'Jane', 'title' => 'Uber Cash', 'body' => 'hi', 'organization' => 'Family', 'organization_id' => 7, 'perk_id' => 3, 'url' => 'https://kippan.test/perks/7/3'], read: true);
        $this->notify($other, ['kind' => 'entry-mention', 'title' => 'Not mine']);

        $this->getJson('/api/v1/notifications/unread')->assertOk()->assertExactJson(['unread' => 1]);

        $list = $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('unread', 1)->assertJsonCount(2, 'data');
        $entry = collect($list->json('data'))->firstWhere('kind', 'entry-mention');
        $this->assertSame(['organization_id' => 7, 'entry_id' => 'txn-1', 'read' => false], ['organization_id' => $entry['organization_id'], 'entry_id' => $entry['entry_id'], 'read' => $entry['read']]);
        $perk = collect($list->json('data'))->firstWhere('kind', 'perk-mention');
        $this->assertSame([7, 3, true], [$perk['organization_id'], $perk['perk_id'], $perk['read']]);

        $this->postJson('/api/v1/notifications/read')->assertNoContent();
        $this->getJson('/api/v1/notifications/unread')->assertExactJson(['unread' => 0]);

        $this->deleteJson('/api/v1/notifications/'.$old)->assertNoContent();
        $this->getJson('/api/v1/notifications')->assertJsonCount(1, 'data');

        $this->deleteJson('/api/v1/notifications')->assertNoContent();
        $this->getJson('/api/v1/notifications')->assertJsonCount(0, 'data');
        $this->assertSame(1, $other->notifications()->count());
    }
}
