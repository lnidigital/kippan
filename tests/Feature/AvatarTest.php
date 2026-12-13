<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\TransactionComment;
use App\Models\User;
use App\Notifications\MentionedInComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class AvatarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.attachments' => 'local']);
    }

    private function photo(int $w = 800, int $h = 600): UploadedFile
    {
        $image = imagecreatetruecolor($w, $h);
        ob_start();
        imagejpeg($image);

        return UploadedFile::fake()->createWithContent('me.jpg', (string) ob_get_clean());
    }

    public function test_a_photo_is_cropped_square_shrunk_and_replaces_the_old_one(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test('pages::settings.profile')->set('photo', $this->photo())->assertHasNoErrors();
        $first = $user->fresh()->avatar_path;
        Storage::disk('local')->assertExists($first);
        [$w, $h] = getimagesizefromstring(Storage::disk('local')->get($first));
        $this->assertSame([256, 256], [$w, $h]);

        Livewire::test('pages::settings.profile')->set('photo', $this->photo(300, 900));
        $second = $user->fresh()->avatar_path;
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);

        Livewire::test('pages::settings.profile')->set('photo', UploadedFile::fake()->createWithContent('notes.txt', 'hello'))->assertHasErrors('photo');

        Livewire::test('pages::settings.profile')->call('removePhoto');
        $this->assertNull($user->fresh()->avatar_path);
        Storage::disk('local')->assertMissing($second);
    }

    public function test_only_people_who_share_an_organization_see_it_and_the_signed_link_works_alone(): void
    {
        $owner = User::factory()->create();
        $partner = User::factory()->create();
        $stranger = User::factory()->create();
        Organization::find($owner->current_organization_id)->users()->attach($partner->id, ['role' => Organization::MEMBER]);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/user/avatar', ['photo' => $this->photo()])->assertOk()->assertJsonPath('data.avatar_url', $owner->fresh()->apiAvatarUrl());
        $owner = $owner->fresh();

        $this->actingAs($partner)->get($owner->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($stranger)->get($owner->avatarUrl())->assertNotFound();
        Sanctum::actingAs($stranger);
        $this->getJson(route('api.v1.avatar', $owner))->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->get($owner->signedAvatarUrl())->assertOk();
        $this->get(route('avatar.signed', $owner))->assertForbidden();

        // Members and comments carry it through the API.
        Sanctum::actingAs($partner);
        $members = collect($this->getJson('/api/v1/organizations/'.$owner->current_organization_id)->json('data.members'));
        $this->assertSame($owner->apiAvatarUrl(), $members->firstWhere('id', $owner->id)['avatar_url']);

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/v1/user/avatar')->assertOk()->assertJsonPath('data.avatar_url', null);
    }

    public function test_a_mention_push_carries_the_authors_photo(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        Livewire::test('pages::settings.profile')->set('photo', $this->photo());
        $owner = $owner->fresh();

        $account = $owner->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        $entry = $owner->transactions()->create(['client_id' => 't1', 'date' => '2026-12-12', 'account_id' => $account->id, 'amount_cents' => -500, 'kind' => 'expense', 'note' => 'Coffee']);
        $comment = new TransactionComment(['body' => 'Hey @Jamie']);
        $comment->forceFill(['transaction_id' => $entry->id, 'user_id' => $owner->id])->save();

        $fcm = (new MentionedInComment($comment))->toFcm($owner)->toArray();
        $this->assertStringContainsString('/avatars/'.$owner->id.'/signed', $fcm['notification']['image']);
        $this->assertSame(1, $fcm['apns']['payload']['aps']['mutable-content']);
        $this->assertSame($owner->name, $fcm['data']['sender_name']);
        $this->assertSame((string) $owner->id, $fcm['data']['sender_id']);
        $this->assertSame($fcm['notification']['image'], $fcm['data']['sender_avatar']);
        $this->assertSame($owner->id, (new MentionedInComment($comment))->toArray($owner)['author_id']);
    }
}
