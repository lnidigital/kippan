<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TagApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_tags_entries_and_reads_which_have_tags_and_files(): void
    {
        Storage::fake('local');
        config(['filesystems.attachments' => 'local']);
        $user = User::factory()->create();
        $account = $user->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        foreach (['txn-1', 'txn-2'] as $id) {
            $user->transactions()->create(['client_id' => $id, 'date' => '2026-12-08', 'account_id' => $account->id, 'amount_cents' => -100, 'kind' => 'expense']);
        }
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/transactions/txn-1/tags', ['name' => '#Work'])->assertCreated()->assertJsonPath('data', ['work']);
        $this->postJson('/api/v1/transactions/txn-1/tags', ['name' => 'tax'])->assertJsonPath('data', ['tax', 'work']);
        $this->postJson('/api/v1/transactions/txn-2/attachments', ['file' => UploadedFile::fake()->image('r.jpg')])->assertCreated();

        $this->getJson('/api/v1/entry-extras')
            ->assertJsonPath('tags.txn-1', ['tax', 'work'])
            ->assertJsonPath('with_files', ['txn-2'])
            ->assertJsonPath('all_tags', ['tax', 'work']);

        $this->deleteJson('/api/v1/transactions/txn-1/tags/Work')->assertJsonPath('data', ['tax']);
        $this->getJson('/api/v1/entry-extras')->assertJsonPath('all_tags', ['tax']);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/transactions/txn-1/tags', ['name' => 'x'])->assertNotFound();
    }
}
