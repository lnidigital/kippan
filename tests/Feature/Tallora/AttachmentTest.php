<?php

namespace Tests\Feature\Tallora;

use App\Models\Organization;
use App\Models\TransactionAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class AttachmentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.attachments' => 'local']);
        $this->travelTo('2026-12-08 12:00:00');

        $this->user = User::factory()->create();
        $account = $this->user->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        foreach (['txn-1', 'txn-2'] as $id) {
            $this->user->transactions()->create(['client_id' => $id, 'date' => '2026-12-08', 'account_id' => $account->id,
                'amount_cents' => -1500, 'kind' => 'expense', 'note' => 'Hardware store']);
        }
    }

    public function test_photos_and_pdfs_attach_from_the_details_view_and_show_on_activity(): void
    {
        $this->actingAs($this->user);

        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-1')
            ->set('uploads', [UploadedFile::fake()->image('receipt.jpg'), UploadedFile::fake()->create('warranty.pdf', 200, 'application/pdf')])
            ->assertSet('viewing', true)
            ->assertSee('receipt.jpg')
            ->assertSee('warranty.pdf');

        $files = TransactionAttachment::all();
        $this->assertCount(2, $files);
        Storage::disk('local')->assertExists($files->pluck('path')->all());

        $this->get(route('ledger.attachment', $files->first()->id))->assertOk();

        Livewire::test('pages::ledger.activity')->assertSeeHtml('data-test="row-mark-paper-clip"');
    }

    public function test_other_files_are_refused(): void
    {
        $this->actingAs($this->user);

        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-1')
            ->set('uploads', [UploadedFile::fake()->create('script.exe', 10, 'application/octet-stream')]);

        $this->assertSame(0, TransactionAttachment::count());
    }

    public function test_deleting_the_entry_or_the_file_removes_it_from_the_disk(): void
    {
        Sanctum::actingAs($this->user);

        $id = $this->postJson('/api/v1/transactions/txn-2/attachments', ['file' => UploadedFile::fake()->image('a.png')])
            ->assertCreated()->assertJsonPath('data.isImage', true)->json('data.id');
        $path = TransactionAttachment::findOrFail($id)->path;

        $this->getJson('/api/v1/transactions/txn-2/attachments')->assertJsonCount(1, 'data');
        $this->get("/api/v1/attachments/{$id}")->assertOk();

        $this->user->transactions()->where('client_id', 'txn-2')->first()?->delete();
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, TransactionAttachment::count());

        $second = $this->postJson('/api/v1/transactions/txn-1/attachments', ['file' => UploadedFile::fake()->image('b.png')])->json('data.id');
        $secondPath = TransactionAttachment::findOrFail($second)->path;
        $this->deleteJson("/api/v1/attachments/{$second}")->assertNoContent();
        Storage::disk('local')->assertMissing($secondPath);
    }

    public function test_someone_outside_the_organization_cannot_see_the_file(): void
    {
        Sanctum::actingAs($this->user);
        $id = $this->postJson('/api/v1/transactions/txn-1/attachments', ['file' => UploadedFile::fake()->image('a.png')])->json('data.id');

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->get(route('ledger.attachment', $id))->assertNotFound();
        Sanctum::actingAs($stranger);
        $this->deleteJson("/api/v1/attachments/{$id}")->assertNotFound();
        $this->assertSame(1, TransactionAttachment::count());
    }

    public function test_deleting_the_organization_removes_its_files(): void
    {
        Sanctum::actingAs($this->user);
        $id = $this->postJson('/api/v1/transactions/txn-1/attachments', ['file' => UploadedFile::fake()->image('a.png')])->json('data.id');
        $path = TransactionAttachment::findOrFail($id)->path;

        Organization::query()->findOrFail(TransactionAttachment::findOrFail($id)->organization_id)->delete();

        Storage::disk('local')->assertMissing($path);
    }
}
