<?php

use App\Actions\Tallora\ImportTransactions;
use App\Livewire\LedgerComponent;
use App\Tallora\Import\CsvFile;
use App\Tallora\Import\Layout;
use App\Tallora\Import\Review;
use App\Tallora\Recurring\RecurringFinder;
use App\Tallora\Format;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use App\Actions\Tallora\ApplyRules;
use App\Models\ImportBatch;

/**
 * Imports a bank's CSV export into one account.
 *
 * 1. Choose the account and the file.
 * 2. Confirm which column is which. Skipped when this bank's layout was
 *    saved by an earlier import.
 * 3. Review every row, with a suggested category, before anything is written.
 */
new #[Title('Import')] class extends LedgerComponent {
    /** Sees hidden categories: duplicates and earlier categories are checked against every entry, hidden ones too. */
    protected bool $withHidden = true;

    use WithFileUploads;

    /** upload, layout or review. */
    public string $step = 'upload';

    public ?string $accountId = null;

    /** @var TemporaryUploadedFile|null */
    public $file = null;

    /** The layout being confirmed, as {@see Layout::toArray()}. */
    public array $layout = [];

    /** Whether the layout came from an earlier import of this bank's file. */
    public bool $savedLayout = false;

    /** @var list<array{line: int, key: string, date: string, description: string, cents: int, bankCategory: ?string, kind: string, categoryId: ?string, learnedId: ?string, status: string, reason: string}> */
    public array $rows = [];

    public bool $showImported = false;

    /** Give rows the category already used for the same item. */
    public bool $useHistory = true;

    public function mount(): void
    {
        // A card is the account people most often import, so it is offered first.
        $live = $this->ledger->liveAccounts();
        $card = collect($live)->first(fn ($a) => $a->kind === \App\Enums\AccountKind::Card);
        $this->accountId = ($card ?? $live[0] ?? null)?->id;
    }

    public function updatedFile(): void
    {
        $this->resetErrorBag();
        $this->validate([
            'accountId' => ['required', 'string'],
            'file' => ['required', 'file', 'max:5120'],
        ], ['accountId.required' => __('Choose the account this file is for.')]);

        if ($this->ledger->account($this->accountId) === null) {
            $this->addError('accountId', __('Choose the account this file is for.'));

            return;
        }

        $csv = $this->csv();

        if ($csv->rows === []) {
            $this->addError('file', __('That file has no rows to import. Download a CSV of your account activity from your bank and choose it here.'));

            return;
        }

        $saved = $this->user()->importLayouts()->where('signature', $csv->signature())->first();
        $this->savedLayout = $saved !== null;
        $this->layout = $saved !== null ? Layout::fromArray($saved->layout + ['name' => $saved->name])->toArray() : Layout::detect($csv)->toArray();

        $saved !== null ? $this->review() : $this->step = 'layout';
    }

    /**
     * Reads every row with the confirmed layout, and moves to the review.
     */
    public function review(): void
    {
        $layout = Layout::fromArray($this->layout);
        $this->layout = $layout->toArray();
        $this->rows = (new Review($this->ledger, (string) $this->accountId, $this->deletedKeys(), $this->bankReferences(), $this->ruleCategory()))->rows($this->csv(), $layout, $this->useHistory);
        $this->showImported = false;
        $this->step = 'review';
    }

    public function editLayout(): void
    {
        $this->step = 'layout';
    }

    public function updatedRows(mixed $value, string $key): void
    {
        // A category from the other side of the ledger would be silently wrong.
        if (preg_match('/^(\d+)\.kind$/', $key, $m)) {
            $row = &$this->rows[(int) $m[1]];
            $row['categoryId'] = in_array($row['kind'], ['expense', 'income'], true)
                ? (new Review($this->ledger, (string) $this->accountId, rule: $this->ruleCategory()))->suggest($row['description'], $row['bankCategory'], $row['kind'], $this->useHistory)
                : $row['categoryId'];
            $row['learnedId'] = in_array($row['kind'], ['expense', 'income'], true)
                ? (new Review($this->ledger, (string) $this->accountId))->learned($row['description'], $row['kind'])
                : null;
        }
    }

    /**
     * Ticking or unticking "use earlier categories" changes only the rows it
     * decided, never a category the user picked.
     */
    public function updatedUseHistory(): void
    {
        $review = new Review($this->ledger, (string) $this->accountId);

        foreach ($this->rows as &$row) {
            // A rule's category stays: the rule was written on purpose.
            if (! in_array($row['kind'], ['expense', 'income'], true) || ($row['learnedId'] ?? null) === null || ($row['byRule'] ?? null) !== null) {
                continue;
            }

            $bank = $review->fromBank($row['bankCategory'], $row['kind']);

            if ($this->useHistory && ($row['categoryId'] === null || $row['categoryId'] === $bank)) {
                $row['categoryId'] = $row['learnedId'];
            } elseif (! $this->useHistory && $row['categoryId'] === $row['learnedId']) {
                $row['categoryId'] = $bank;
            }
        }
    }

    /**
     * The bank's references already on the account's entries, so a re-import
     * of the same charge is recognised whatever its note now says.
     *
     * @return list<string>
     */
    private function bankReferences(): array
    {
        return $this->user()->transactions()
            ->whereHas('account', fn ($q) => $q->where('client_id', (string) $this->accountId))
            ->whereNotNull('bank_reference')
            ->pluck('bank_reference')
            ->all();
    }

    /**
     * The category a rule gives a row on this account, as a client id.
     *
     * @return \Closure(string, int): ?string
     */
    private function ruleCategory(): \Closure
    {
        $rules = ApplyRules::for($this->user()->organization());
        $accountId = $this->user()->accounts()->where('client_id', (string) $this->accountId)->value('id');

        return fn (string $description, int $cents) => $rules->isEmpty() ? null : $rules->category([$description], $accountId, $cents)?->client_id;
    }

    public function import(): void
    {
        $csv = $this->csv();
        $layout = Layout::fromArray($this->layout);
        $count = (new ImportTransactions)->handle($this->user(), (string) $this->accountId, $this->rows, $csv->signature(), $layout);

        $account = $this->ledger->account($this->accountId)?->name ?? '';
        $this->remember($account, $layout->name, $count);
        $this->reset('file', 'rows', 'layout', 'savedLayout', 'showImported');
        $this->step = 'upload';

        Flux::toast(variant: 'success', text: __(':count imported into :account.', ['count' => Format::plural($count, 'entry', 'entries'), 'account' => $account]));
        $this->ledgerChanged();
    }

    /**
     * Keeps the file and what was in it, for the history below the upload.
     */
    private function remember(string $account, string $bank, int $imported): void
    {
        $bytes = (string) $this->file?->get();
        $dates = array_values(array_filter(array_column($this->rows, 'date'), fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1));
        sort($dates);

        $this->user()->organization()->importBatches()->create([
            'user_id' => $this->user()->id,
            'account_client_id' => (string) $this->accountId,
            'account_name' => $account,
            'filename' => mb_substr($this->file?->getClientOriginalName() ?: 'import.csv', 0, 255),
            'bank' => $bank !== '' ? $bank : null,
            'row_count' => count($this->rows),
            'imported_count' => $imported,
            'first_date' => $dates[0] ?? null,
            'last_date' => $dates === [] ? null : $dates[count($dates) - 1],
            'size' => strlen($bytes),
            'contents' => ImportBatch::pack($bytes),
        ]);
    }

    /**
     * Earlier imports into this organization, newest first.
     *
     * @return \Illuminate\Support\Collection<int, ImportBatch>
     */
    #[\Livewire\Attributes\Computed]
    public function history(): \Illuminate\Support\Collection
    {
        return $this->user()->organization()->importBatches()->with('user:id,name')->latest()->latest('id')->limit(50)->get();
    }

    /**
     * Forgets a file. The entries it brought in stay.
     */
    public function forgetImport(int $id): void
    {
        $this->user()->organization()->importBatches()->whereKey($id)->delete();
        unset($this->history);
    }

    /**
     * How many repeating charges are waiting on the Recurring page.
     */
    public function recurringFound(): int
    {
        $dismissed = $this->user()->recurringDismissals()->pluck('key')->all();

        return count((new RecurringFinder($this->ledger, $dismissed))->find());
    }

    /**
     * Import keys of the imported entries this user deleted.
     *
     * @return list<string>
     */
    private function deletedKeys(): array
    {
        /** @var list<string> */
        return $this->user()->deletedImports()->pluck('key')->all();
    }

    public function startOver(): void
    {
        $this->reset('file', 'rows', 'layout', 'savedLayout', 'showImported');
        $this->resetErrorBag();
        $this->step = 'upload';
    }

    /**
     * The first rows read with the layout as it stands, so a wrong column shows at once.
     *
     * @return list<array{date: string, cents: int, description: string, bankCategory: ?string}|string>
     */
    public function sample(): array
    {
        $layout = Layout::fromArray($this->layout);

        return array_map(fn ($row) => $layout->read($row), array_slice($this->csv()->rows, 0, 6));
    }

    public function csv(): CsvFile
    {
        return CsvFile::parse((string) $this->file?->get());
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = $this->symbol();
    $account = $ledger->account($accountId);
    $columns = $step === 'upload' ? [] : $this->csv()->header;
    $spendCategories = array_values(array_filter($ledger->categories(), fn ($c) => ! $c->isIncome));
    $incomeCategories = array_values(array_filter($ledger->categories(), fn ($c) => $c->isIncome));
    $kept = array_values(array_filter($rows, fn ($r) => in_array($r['kind'], ['expense', 'income'], true)));
    $counts = array_count_values(array_column($rows, 'status'));
@endphp

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Import')" :subheading="__('Bring in a CSV of your account activity from your bank. You choose which rows to keep before anything is added, and an overlapping file never adds the same row twice.')" :wide="true">
        <div class="my-6 space-y-6">
            @if ($step === 'upload')
                @if (($found = $this->recurringFound()) > 0)
                    <flux:callout icon="arrow-path" color="sky" data-test="import-recurring">
                        <flux:callout.heading>{{ __('Kippan spotted :count that repeat', ['count' => Format::plural($found, 'charge')]) }}</flux:callout.heading>
                        <flux:callout.text>
                            {{ __('Subscriptions and bills in your entries that are not on your Recurring list yet, or have changed price.') }}
                            <flux:link :href="route('ledger.bills')" wire:navigate>{{ __('Review them') }}</flux:link>
                        </flux:callout.text>
                    </flux:callout>
                @endif

                <div class="max-w-lg space-y-5">
                    <flux:select wire:model="accountId" :label="__('Account')" data-test="import-account">
                        @foreach ($ledger->liveAccounts() as $option)
                            <flux:select.option :value="$option->id">{{ $option->name }} ({{ Format::accountKind($option->kind) }})</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input type="file" wire:model="file" accept=".csv,text/csv" :label="__('Bank file (CSV)')" data-test="import-file" />

                    <flux:text class="text-sm">
                        {{ __('On your bank’s website, open the account’s activity, choose Download or Export, and pick CSV (sometimes called Spreadsheet or Excel). Chase, American Express, Capital One, Citi, Discover, Bank of America and Wells Fargo files are recognized; any other bank’s file works too, after you confirm its columns once.') }}
                    </flux:text>
                </div>

                <section class="space-y-3" data-test="import-history">
                    <flux:heading size="lg">{{ __('Earlier imports') }}</flux:heading>

                    @if ($this->history->isEmpty())
                        <flux:text class="text-sm">{{ __('Files you import are listed here, with the dates they cover, so you can see what is in already and download the file again.') }}</flux:text>
                    @else
                        <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                            <table class="w-full text-sm">
                                <thead class="bg-zinc-50 text-left text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">
                                    <tr>
                                        <th class="px-3 py-2">{{ __('Activity dates') }}</th>
                                        <th class="px-3 py-2">{{ __('Account') }}</th>
                                        <th class="px-3 py-2">{{ __('File') }}</th>
                                        <th class="px-3 py-2 text-right">{{ __('Entries') }}</th>
                                        <th class="px-3 py-2">{{ __('Imported') }}</th>
                                        <th class="px-3 py-2"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                    @foreach ($this->history as $batch)
                                        <tr wire:key="batch-{{ $batch->id }}" data-test="import-history-row">
                                            <td class="whitespace-nowrap px-3 py-2 font-medium" data-test="import-history-range">
                                                @if ($batch->first_date)
                                                    {{ $batch->first_date->format('j M Y') }} – {{ $batch->last_date->format('j M Y') }}
                                                @else
                                                    —
                                                @endif
                                            </td>
                                            <td class="px-3 py-2">{{ $batch->account_name }}</td>
                                            <td class="max-w-56 px-3 py-2">
                                                <div class="truncate" title="{{ $batch->filename }}">{{ $batch->filename }}</div>
                                                @if ($batch->bank)
                                                    <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $batch->bank }}</div>
                                                @endif
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                                                {{ __(':imported of :rows', ['imported' => $batch->imported_count, 'rows' => $batch->row_count]) }}
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2 text-zinc-500 dark:text-zinc-400">
                                                <span title="{{ $batch->created_at->timezone(auth()->user()->timezone ?: config('app.timezone'))->format('j M Y, H:i') }}">{{ $batch->created_at->diffForHumans() }}</span>
                                                @if ($batch->user && $batch->user->id !== auth()->id())
                                                    · {{ $batch->user->name }}
                                                @endif
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2 text-right">
                                                <flux:button size="sm" icon="arrow-down-tray" :href="route('ledger.import.file', $batch->id)" data-test="import-history-download">{{ __('Download') }}</flux:button>
                                                <flux:button size="sm" variant="ghost" icon="trash" wire:click="forgetImport({{ $batch->id }})" wire:confirm="{{ __('Remove this file from the history? The entries it brought in stay.') }}" :aria-label="__('Remove from history')" data-test="import-history-forget" />
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <flux:text class="text-xs">{{ __('“Entries” is how many rows were imported out of the rows in the file; the rest were skipped, already in, or not entries.') }}</flux:text>
                    @endif
                </section>
            @elseif ($step === 'layout')
                <div class="space-y-5" data-test="import-layout">
                    <flux:callout icon="table-cells">
                        <flux:callout.heading>{{ $layout['name'] !== '' ? __('This looks like a :bank file', ['bank' => $layout['name']]) : __('Tell Kippan how this file is laid out') }}</flux:callout.heading>
                        <flux:callout.text>{{ __('Check each column below against the preview. Kippan remembers it, so the next file from this bank goes straight to the review.') }}</flux:callout.text>
                    </flux:callout>

                    <div class="grid grid-cols-2 gap-4 md:grid-cols-3">
                        <flux:input wire:model.live.debounce.500ms="layout.name" :label="__('Bank')" :placeholder="__('e.g. Chase credit card')" />

                        <flux:select wire:model.live="layout.dateColumn" :label="__('Date column')" data-test="layout-date">
                            @foreach ($columns as $i => $name)
                                <flux:select.option :value="$i">{{ $name }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model.live="layout.dateFormat" :label="__('Date format')" data-test="layout-date-format">
                            @foreach (Layout::DATE_FORMATS as $format => $example)
                                <flux:select.option :value="$format">{{ $example }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model.live="layout.descriptionColumn" :label="__('Description column')" data-test="layout-description">
                            @foreach ($columns as $i => $name)
                                <flux:select.option :value="$i">{{ $name }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model.live="layout.categoryColumn" :label="__('Bank’s category column')" data-test="layout-category">
                            <flux:select.option value="">{{ __('None') }}</flux:select.option>
                            @foreach ($columns as $i => $name)
                                <flux:select.option :value="$i">{{ $name }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model.live="layout.amountMode" :label="__('Amounts are in')" data-test="layout-amount-mode">
                            <flux:select.option value="single">{{ __('One column') }}</flux:select.option>
                            <flux:select.option value="split">{{ __('Two columns: out and in') }}</flux:select.option>
                        </flux:select>

                        @if (($layout['amountMode'] ?? 'single') === 'split')
                            <flux:select wire:model.live="layout.debitColumn" :label="__('Money out column')" data-test="layout-debit">
                                <flux:select.option value="">{{ __('None') }}</flux:select.option>
                                @foreach ($columns as $i => $name)
                                    <flux:select.option :value="$i">{{ $name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:select wire:model.live="layout.creditColumn" :label="__('Money in column')" data-test="layout-credit">
                                <flux:select.option value="">{{ __('None') }}</flux:select.option>
                                @foreach ($columns as $i => $name)
                                    <flux:select.option :value="$i">{{ $name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @else
                            <flux:select wire:model.live="layout.amountColumn" :label="__('Amount column')" data-test="layout-amount">
                                @foreach ($columns as $i => $name)
                                    <flux:select.option :value="$i">{{ $name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:select wire:model.live="layout.spending" :label="__('Purchases are written as')" data-test="layout-spending">
                                <flux:select.option value="negative">{{ __('Negative, e.g. -12.50') }}</flux:select.option>
                                <flux:select.option value="positive">{{ __('Positive, e.g. 12.50') }}</flux:select.option>
                            </flux:select>
                        @endif
                    </div>

                    <details class="group rounded-lg border border-zinc-200 dark:border-zinc-700" data-test="layout-details" @if (collect(Layout::DETAIL_COLUMNS)->keys()->contains(fn ($k) => ($layout[$k] ?? null) !== null && ($layout[$k] ?? '') !== '')) open @endif>
                        <summary class="cursor-pointer select-none px-4 py-3 text-sm font-medium">
                            {{ __('More details to keep (optional)') }}
                            <span class="font-normal text-zinc-500 dark:text-zinc-400">· {{ __('saved on each entry and shown in its details') }}</span>
                        </summary>
                        <div class="grid grid-cols-2 gap-4 px-4 pb-4 md:grid-cols-3">
                            @foreach (Layout::DETAIL_COLUMNS as $property => $label)
                                <flux:select wire:model.live="layout.{{ $property }}" :label="__($label)" data-test="layout-{{ $property }}">
                                    <flux:select.option value="">{{ __('None') }}</flux:select.option>
                                    @foreach ($columns as $i => $name)
                                        <flux:select.option :value="$i">{{ $name }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            @endforeach
                        </div>
                    </details>

                    <div>
                        <flux:heading size="sm" class="mb-2">{{ __('How the first rows read') }}</flux:heading>
                        <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700" data-test="layout-sample">
                            @foreach ($this->sample() as $read)
                                @if (is_string($read))
                                    <div class="py-2 text-sm text-[#9B2C1E] dark:text-[#F0A093]">{{ $read }}</div>
                                @else
                                    <x-ledger.row :title="$read['description']" :subtitle="Format::dayDate(\App\Tallora\Day::parse($read['date'])).($read['bankCategory'] ? ' · '.$read['bankCategory'] : '')" :cents="$read['cents']" :symbol="$symbol" class="py-2" />
                                @endif
                            @endforeach
                        </flux:card>
                        <flux:text class="mt-2 text-xs">{{ __('Purchases should show in red with a minus sign, and payments or refunds in green.') }}</flux:text>
                    </div>

                    <div class="flex gap-2">
                        <flux:button variant="ghost" wire:click="startOver">{{ __('Start over') }}</flux:button>
                        <flux:spacer />
                        <flux:button variant="primary" wire:click="review" data-test="layout-continue">{{ __('Continue to review') }}</flux:button>
                    </div>
                </div>
            @else
                <div class="space-y-4" data-test="import-review">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <flux:text>
                            {{ __(':file into :account', ['file' => $file?->getClientOriginalName() ?? __('Bank file'), 'account' => $account?->name ?? '']) }}
                            @if ($savedLayout)
                                · {{ __('read as :bank', ['bank' => $layout['name'] ?: __('your saved layout')]) }}
                            @endif
                            · <flux:link wire:click="editLayout" class="cursor-pointer text-sm">{{ __('Change columns') }}</flux:link>
                        </flux:text>
                        <flux:text class="text-sm" data-test="import-summary">
                            {{ __(':count to import', ['count' => Format::plural(count($kept), 'entry', 'entries')]) }}
                            @if (($counts['imported'] ?? 0) > 0)
                                · {{ __(':n imported before', ['n' => $counts['imported']]) }}
                            @endif
                            @if (($counts['duplicate'] ?? 0) > 0)
                                · {{ __(':n look like entries you made', ['n' => $counts['duplicate']]) }}
                            @endif
                            @if (($counts['possible'] ?? 0) > 0)
                                · <span class="text-amber-700 dark:text-amber-400">{{ __(':n might be entries you made', ['n' => $counts['possible']]) }}</span>
                            @endif
                            @if (($counts['deleted'] ?? 0) > 0)
                                · {{ __(':n you deleted before', ['n' => $counts['deleted']]) }}
                            @endif
                            @if (($counts['error'] ?? 0) > 0)
                                · {{ __(':n could not be read', ['n' => $counts['error']]) }}
                            @endif
                        </flux:text>
                    </div>

                    @php($fromHistory = count(array_filter($rows, fn ($r) => in_array($r['kind'], ['expense', 'income'], true) && ($r['learnedId'] ?? null) !== null && $r['categoryId'] === $r['learnedId'])))
                    <flux:field variant="inline" data-test="import-use-history">
                        <flux:checkbox wire:model.live="useHistory" />
                        <flux:label>
                            {{ __('Give each entry the category you already use for the same item') }}
                            @if ($useHistory && $fromHistory > 0)
                                <span class="text-zinc-500">· {{ __(':n set this way', ['n' => $fromHistory]) }}</span>
                            @endif
                        </flux:label>
                    </flux:field>

                    <flux:error name="rows" />

                    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-left text-xs text-zinc-500 dark:bg-zinc-900 dark:text-zinc-400">
                                <tr>
                                    <th class="px-3 py-2 font-medium">{{ __('Date') }}</th>
                                    <th class="px-3 py-2 font-medium">{{ __('Description') }}</th>
                                    <th class="px-3 py-2 text-right font-medium">{{ __('Amount') }}</th>
                                    <th class="px-3 py-2 font-medium">{{ __('Keep as') }}</th>
                                    <th class="px-3 py-2 font-medium">{{ __('Category') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-700">
                                @foreach ($rows as $i => $row)
                                    @continue($row['status'] === 'imported' && ! $showImported)
                                    <tr wire:key="row-{{ $row['line'] }}" @class(['opacity-50' => $row['kind'] === 'skip']) data-test="import-row" data-status="{{ $row['status'] }}">
                                        <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $row['date'] !== '' ? Format::shortDate(\App\Tallora\Day::parse($row['date'])) : '—' }}</td>
                                        <td class="px-3 py-2">
                                            <div class="max-w-xs truncate" title="{{ $row['description'] }}">{{ $row['description'] }}</div>
                                            @if ($row['reason'] !== '')
                                                <div @class(['text-xs', 'text-[#9B2C1E] dark:text-[#F0A093]' => $row['status'] === 'error', 'text-amber-700 dark:text-amber-400' => $row['status'] === 'possible', 'text-zinc-500 dark:text-zinc-400' => ! in_array($row['status'], ['error', 'possible'], true)])>{{ $row['reason'] }}</div>
                                            @elseif ($row['bankCategory'])
                                                <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Bank: :category', ['category' => $row['bankCategory']]) }}</div>
                                            @endif
                                        </td>
                                        <td @class(['whitespace-nowrap px-3 py-2 text-right font-semibold tabular-nums', 'text-[#B0483B] dark:text-[#E08A7C]' => $row['cents'] < 0, 'text-[#2E8C7A] dark:text-[#6FC7B2]' => $row['cents'] > 0])>
                                            {{ $row['status'] === 'error' ? '' : Format::money($row['cents'], $symbol, true) }}
                                        </td>
                                        <td class="px-3 py-2">
                                            @if ($row['status'] !== 'error')
                                                <select wire:model.live="rows.{{ $i }}.kind" class="rounded-md border border-zinc-200 bg-white px-2 py-1 text-sm dark:border-zinc-600 dark:bg-zinc-800" data-test="row-kind">
                                                    <option value="expense">{{ __('Spent') }}</option>
                                                    <option value="income">{{ __('Received') }}</option>
                                                    <option value="skip">{{ __('Skip') }}</option>
                                                </select>
                                            @endif
                                        </td>
                                        <td class="px-3 py-2">
                                            @if (in_array($row['kind'], ['expense', 'income'], true))
                                                <select wire:model="rows.{{ $i }}.categoryId" class="max-w-44 rounded-md border border-zinc-200 bg-white px-2 py-1 text-sm dark:border-zinc-600 dark:bg-zinc-800" data-test="row-category">
                                                    <option value="">{{ __('Uncategorized') }}</option>
                                                    @foreach ($row['kind'] === 'income' ? $incomeCategories : $spendCategories as $category)
                                                        <option value="{{ $category->id }}">{{ $category->name }}</option>
                                                    @endforeach
                                                </select>
                                                @if ($useHistory && ($row['learnedId'] ?? null) !== null && $row['categoryId'] === $row['learnedId'])
                                                    <div class="mt-0.5 text-xs text-zinc-400" data-test="row-learned">{{ __('as before') }}</div>
                                                @endif
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if (($counts['imported'] ?? 0) > 0)
                        <flux:button size="sm" variant="ghost" wire:click="$toggle('showImported')">
                            {{ $showImported ? __('Hide rows imported before') : __('Show :n rows imported before', ['n' => $counts['imported']]) }}
                        </flux:button>
                    @endif

                    <div class="flex gap-2">
                        <flux:button variant="ghost" wire:click="startOver">{{ __('Start over') }}</flux:button>
                        <flux:spacer />
                        <flux:button variant="primary" wire:click="import" :disabled="$kept === []" data-test="import-confirm">
                            {{ __('Import :count', ['count' => Format::plural(count($kept), 'entry', 'entries')]) }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </div>
    </x-pages::settings.layout>
</section>
