<?php

use App\Actions\Tallora\RestoreBackup;
use App\Livewire\LedgerComponent;
use App\Tallora\Format;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Title;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Backups, the CSV export, and deleting everything. Mirrors the data section
 * of the app's Me tab, with a file upload where the app reads the clipboard.
 */
new #[Title('Backup & data')] class extends LedgerComponent {
    use WithFileUploads;

    /** The store names, in the order a summary lists them. */
    private const STORES = ['transactions', 'accounts', 'categories', 'envelopes', 'bills'];

    private const SINGULAR = ['transactions' => 'transaction', 'accounts' => 'account', 'categories' => 'category', 'envelopes' => 'envelope', 'bills' => 'bill'];

    /** @var TemporaryUploadedFile|null */
    public $file = null;

    /**
     * What the uploaded file holds, once it has been read and checked.
     *
     * @var array{counts: array<string, int>, exportedAt: ?string}|null
     */
    public ?array $preview = null;

    public function updatedFile(): void
    {
        $this->preview = null;
        $this->resetErrorBag();

        $this->validate(['file' => ['required', 'file', 'max:20480']]);

        $stores = $this->readFile();
        $counts = [];

        foreach (self::STORES as $name) {
            $counts[$name] = count($stores['stores'][$name]['items']);
        }

        $stamp = is_string($stores['exportedAt'] ?? null) ? $stores['exportedAt'] : null;

        $this->preview = ['counts' => $counts, 'exportedAt' => $stamp];
        Flux::modal('restore')->show();
    }

    public function restore(): void
    {
        if ($this->preview === null || $this->file === null) {
            return;
        }

        $backup = $this->readFile();
        (new RestoreBackup)->handle($this->user(), $backup['stores']);

        $total = array_sum($this->preview['counts']);
        $this->reset('file', 'preview');

        Flux::modal('restore')->close();
        Flux::toast(variant: 'success', text: __('Restored. :count are back.', ['count' => Format::plural($total, 'record')]));
        $this->ledgerChanged();
    }

    public function cancelRestore(): void
    {
        $this->reset('file', 'preview');
    }

    public function deleteEverything(): void
    {
        (new RestoreBackup)->handle($this->user(), array_fill_keys(self::STORES, ['v' => 1, 'items' => []]));

        Flux::modal('delete-everything')->close();
        Flux::toast(text: __('Everything deleted. No records are left in your account.'));
        $this->ledgerChanged();
    }

    public function summary(): string
    {
        $parts = [];

        foreach ($this->preview['counts'] ?? [] as $name => $count) {
            if ($count > 0) {
                $parts[] = Format::plural($count, self::SINGULAR[$name], $name);
            }
        }

        return $parts === [] ? __('nothing') : implode(', ', $parts);
    }

    /**
     * The uploaded file, decoded and checked against what a restore needs.
     * Refuses anything that is not a whole backup, with a reason a person can read.
     *
     * @return array{exportedAt?: mixed, stores: array<string, array{v: int, items: array<int, array<string, mixed>>}>}
     */
    private function readFile(): array
    {
        $refuse = fn (string $message) => throw \Illuminate\Validation\ValidationException::withMessages(['file' => $message]);

        $decoded = json_decode((string) $this->file?->get(), true);

        if (! is_array($decoded)) {
            $refuse(__('That is not a backup file: it does not read as JSON.'));
        }

        if (($decoded['kind'] ?? null) !== 'backup' || ! is_array($decoded['stores'] ?? null)) {
            $refuse(__('That file is JSON, but it was not exported by Kippan.'));
        }

        foreach (self::STORES as $name) {
            if (! isset($decoded['stores'][$name])) {
                $refuse(__('That backup is missing its :store, so restoring it would leave the rest of the ledger pointing at nothing.', ['store' => $name]));
            }
        }

        $validator = Validator::make($decoded, RestoreBackup::rules($decoded));

        if ($validator->fails()) {
            $refuse(__('The backup is from Kippan but part of it could not be read: :reason', ['reason' => $validator->errors()->first()]));
        }

        /** @var array{exportedAt?: mixed, stores: array<string, array{v: int, items: array<int, array<string, mixed>>}>} */
        return $decoded;
    }
}; ?>

@php
    $ledger = $this->ledger;
    $entries = count($ledger->data->txns);
    $exportedAt = $preview['exportedAt'] ?? null;
    $when = $exportedAt ? Format::fullDate(\App\Tallora\Day::only(Carbon::parse($exportedAt)->setTimezone(auth()->user()->timezone ?: config('app.timezone')))) : __('an unknown date');
@endphp

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Backup & data')" :subheading="__('Your ledger is kept in your account on the server. A backup is a small file you keep yourself, and the app can restore it too.')">
        <div class="my-6 space-y-8">
            <div class="space-y-3">
                <flux:heading size="sm">{{ __('Backup') }}</flux:heading>
                <flux:text class="text-sm">{{ __('Everything in one file: accounts, categories, envelopes, recurring rules and all :entries.', ['entries' => Format::plural($entries, 'entry', 'entries')]) }}</flux:text>
                <flux:button icon="arrow-down-tray" :href="route('ledger.backup')" data-test="data-backup">{{ __('Download a backup') }}</flux:button>
            </div>

            <div class="space-y-3">
                <flux:heading size="sm">{{ __('Restore') }}</flux:heading>
                <flux:text class="text-sm">{{ __('Choose a backup file. You will see what it holds before anything is replaced.') }}</flux:text>
                <flux:input type="file" wire:model="file" accept=".json,application/json" data-test="data-restore-file" />
            </div>

            <div class="space-y-3">
                <flux:heading size="sm">{{ __('Spreadsheet') }}</flux:heading>
                <flux:text class="text-sm">{{ __('Every entry as CSV, with names instead of ids. The backup is the complete copy; this one is for a spreadsheet.') }}</flux:text>
                <flux:button icon="table-cells" :href="route('ledger.csv')" data-test="data-csv">{{ __('Download as CSV') }}</flux:button>
            </div>

            <flux:separator />

            <div class="space-y-3">
                <flux:heading size="sm">{{ __('Delete everything') }}</flux:heading>
                <flux:text class="text-sm">{{ __('Removes every entry, account, category, envelope and rule from your account. Your sign-in stays.') }}</flux:text>
                <flux:modal.trigger name="delete-everything">
                    <flux:button variant="danger" data-test="data-delete">{{ __('Delete everything') }}</flux:button>
                </flux:modal.trigger>
            </div>
        </div>

        <flux:modal name="restore" class="w-full max-w-md" x-on:close="$wire.cancelRestore()" data-test="restore-modal">
            <div class="space-y-5">
                <flux:heading size="lg">{{ __('Restore this backup?') }}</flux:heading>
                <flux:text>{{ __(':summary, exported on :when. All of it replaces what is in your account, on the web and in the app.', ['summary' => ucfirst($this->summary()), 'when' => $when]) }}</flux:text>
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="restore" data-test="restore-confirm">{{ __('Restore') }}</flux:button>
                </div>
            </div>
        </flux:modal>

        <flux:modal name="delete-everything" class="w-full max-w-md">
            <div class="space-y-5">
                <flux:heading size="lg">{{ __('Delete everything?') }}</flux:heading>
                <flux:text>{{ __('Everything goes, and nothing is kept anywhere else. Download a backup first if you might want any of it back.') }}</flux:text>
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" wire:click="deleteEverything" data-test="delete-confirm">{{ __('Delete everything') }}</flux:button>
                </div>
            </div>
        </flux:modal>
    </x-pages::settings.layout>
</section>
