<?php

use App\Actions\Tallora\DeleteTransaction;
use App\Actions\Tallora\DeleteTransfer;
use App\Actions\Tallora\LinkTransfer;
use App\Actions\Tallora\UpsertTransaction;
use App\Enums\TransactionKind;
use App\Models\User;
use App\Tallora\Data\Txn;
use App\Tallora\Day;
use App\Tallora\Format;
use App\Tallora\Ledger;
use App\Tallora\Today;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The web's Activity: every entry, filtered and grouped by day, newest first.
 * Mirrors the app's activity_controller.dart.
 *
 * Entries can be ticked and changed together: a category or an account for
 * all of them, or deleted. Each change goes through the same actions as the
 * entry form, so the same rules apply.
 */
new #[Title('Activity')] class extends Component {
    /** How many entries a page shows before "Show more". */
    private const PAGE = 100;

    /** The category filter's value for entries with no category. */
    public const UNCATEGORIZED = 'none';

    #[Url(as: 'q', except: '')]
    public string $query = '';

    /** all, out, in or transfers. */
    #[Url(except: 'all')]
    public string $filter = 'all';

    #[Url(as: 'account', except: '')]
    public string $accountId = '';

    #[Url(as: 'category', except: '')]
    public string $categoryId = '';

    /** A tag name; only entries carrying it are shown. */
    #[Url(as: 'tag', except: '')]
    public string $tag = '';

    /** Amount range in the currency, e.g. "20" or "49.99"; the size of the amount, in or out. */
    #[Url(as: 'min', except: '')]
    public string $minAmount = '';

    #[Url(as: 'max', except: '')]
    public string $maxAmount = '';

    public int $limit = self::PAGE;

    /** Whether the checkboxes for changing several entries at once are showing. */
    public bool $selecting = false;

    /** @var list<string> The app ids of the ticked entries. */
    public array $selected = [];

    /** What the bulk bar would set on the ticked entries. */
    public string $bulkCategoryId = '';

    public string $bulkAccountId = '';

    #[Computed]
    public function ledger(): Ledger
    {
        // Hidden categories stay out unless the filter asks for one by name.
        return Today::ledger(Auth::user(), withHidden: $this->categoryId !== '' && $this->categoryId !== 'none'
            && Auth::user()->categories()->where('client_id', $this->categoryId)->where('hidden', true)->exists());
    }

    #[On('ledger-changed')]
    public function refreshLedger(): void
    {
        unset($this->ledger, $this->matching, $this->recurring, $this->needsLook, $this->withFiles, $this->tagsByEntry);

        // An entry deleted from its dialog can't stay ticked.
        $ids = array_map(fn (Txn $t) => $t->id, $this->ledger->txns());
        $this->selected = array_values(array_intersect($this->selected, $ids));
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['query', 'filter', 'accountId', 'categoryId', 'tag', 'minAmount', 'maxAmount'], true)) {
            // A changed filter could hide ticked entries; acting on what can't be seen is a trap.
            $this->limit = self::PAGE;
            $this->clearSelection();
        }

        if ($property === 'categoryId') {
            // Picking a hidden category brings its entries in; leaving it takes them out.
            unset($this->ledger, $this->matching, $this->recurring);
        }
    }

    /** Ticks every entry shown, or unticks them when all already are. */
    public function toggleShown(): void
    {
        $shown = $this->shownIds();
        $this->selected = array_diff($shown, $this->selected) === []
            ? array_values(array_diff($this->selected, $shown))
            : array_values(array_unique([...$this->selected, ...$shown]));
    }

    public function clearSelection(): void
    {
        $this->reset('selected', 'bulkCategoryId', 'bulkAccountId');
    }

    /** Shows the checkboxes, or hides them and forgets the ticks. */
    public function toggleSelecting(): void
    {
        $this->selecting = ! $this->selecting;
        $this->clearSelection();
    }

    /**
     * Puts the ticked spending and income entries in one category. Only
     * entries of the category's own kind change: a spending category can't
     * go on income, and transfers have no category.
     */
    public function bulkCategorize(): void
    {
        $category = $this->ledger->category($this->bulkCategoryId);

        if ($category === null) {
            $this->addError('bulkCategoryId', __('Choose a category.'));

            return;
        }

        $kind = $category->isIncome ? TransactionKind::Income : TransactionKind::Expense;

        $this->bulkUpdate(
            fn (Txn $t) => $t->kind === $kind,
            fn (Txn $t) => ['categoryId' => $category->id],
            __('Moved :entries to :category.', ['category' => $category->name]),
            fn (int $n) => $category->isIncome
                ? __('Skipped :count that :are not income.', ['count' => $n, 'are' => $n === 1 ? 'is' : 'are'])
                : __('Skipped :count that :are not spending.', ['count' => $n, 'are' => $n === 1 ? 'is' : 'are']),
        );
    }

    /** Moves the ticked entries to one account. Transfers stay as they are. */
    public function bulkMoveAccount(): void
    {
        $account = $this->ledger->account($this->bulkAccountId);

        if ($account === null || $account->archived) {
            $this->addError('bulkAccountId', __('Choose an account.'));

            return;
        }

        $this->bulkUpdate(
            fn (Txn $t) => $t->transferId === null,
            fn (Txn $t) => ['accountId' => $account->id],
            __('Moved :entries to :account.', ['account' => $account->name]),
            fn (int $n) => __('Skipped :transfers; delete and re-enter a transfer to change it.', ['transfers' => Format::plural($n, 'transfer')]),
        );
    }

    /** Deletes the ticked entries; a ticked half of a transfer takes its partner with it. */
    /**
     * Joins the two ticked entries, money out of one account and the same
     * amount into another, into a transfer.
     */
    public function bulkLink(): void
    {
        if (count($this->selected) !== 2) {
            Flux::toast(variant: 'warning', text: __('Tick exactly two entries: the money out and the same amount in.'));

            return;
        }

        try {
            (new LinkTransfer)->handle($this->user(), $this->selected[0], $this->selected[1]);
        } catch (ValidationException $e) {
            Flux::toast(variant: 'warning', text: collect($e->errors())->flatten()->first() ?? __('Those two can’t be linked.'));

            return;
        }

        $this->done(__('Linked as a transfer. Neither counts as spending or income now.'));
    }

    public function bulkDelete(): void
    {
        $user = $this->user();
        $entries = $this->selectedEntries();

        if ($entries === []) {
            return;
        }

        DB::transaction(function () use ($user, $entries) {
            $transfers = [];

            foreach ($entries as $t) {
                if ($t->transferId !== null) {
                    $transfers[$t->transferId] = true;
                } else {
                    (new DeleteTransaction)->handle($user, $t->id);
                }
            }

            foreach (array_keys($transfers) as $transferId) {
                (new DeleteTransfer)->handle($user, (string) $transferId);
            }
        });

        $this->done(__('Deleted :entries.', ['entries' => Format::plural(count($entries), 'entry', 'entries')]));
    }

    /**
     * @param  \Closure(Txn): bool  $fits  Whether the change applies to this entry.
     * @param  \Closure(Txn): array<string, string>  $change
     * @param  \Closure(int): string  $skippedText  Says why that many entries were left alone.
     */
    private function bulkUpdate(\Closure $fits, \Closure $change, string $message, \Closure $skippedText): void
    {
        $user = $this->user();
        $entries = $this->selectedEntries();
        $changing = array_values(array_filter($entries, $fits));
        $skipped = count($entries) - count($changing);

        DB::transaction(function () use ($user, $changing, $change) {
            foreach ($changing as $t) {
                (new UpsertTransaction)->handle($user, $t->id, array_merge([
                    'date' => Day::encode($t->date),
                    'accountId' => $t->accountId,
                    'amountCents' => $t->amountCents,
                    'kind' => $t->kind->value,
                    'categoryId' => $t->categoryId,
                    'note' => $t->note,
                    'isSample' => $t->isSample,
                ], $change($t)));
            }
        });

        $text = str_replace(':entries', Format::plural(count($changing), 'entry', 'entries'), $message);

        if ($skipped > 0) {
            $text .= ' '.$skippedText($skipped);
        }

        $this->done($text, $changing === [] ? 'warning' : 'success');
    }

    private function done(string $message, string $variant = 'success'): void
    {
        $this->clearSelection();
        $this->refreshLedger();
        Flux::toast(variant: $variant, text: $message);
    }

    /**
     * The ticked entries, read again from the ledger so nothing stale or
     * foreign is acted on.
     *
     * @return list<Txn>
     */
    private function selectedEntries(): array
    {
        $ids = array_flip($this->selected);

        return array_values(array_filter($this->ledger->txns(), fn (Txn $t) => isset($ids[$t->id])));
    }

    /**
     * @return list<string>
     */
    private function shownIds(): array
    {
        return array_map(fn (Txn $t) => $t->id, array_slice($this->matching, 0, $this->limit));
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }

    public function clearNarrowing(): void
    {
        $this->reset('query', 'filter', 'accountId', 'categoryId', 'tag', 'minAmount', 'maxAmount', 'limit');
    }

    public function showMore(): void
    {
        $this->limit += self::PAGE;
    }

    /** "1,250.50" or "$20" as cents; null for blank or not a number. */
    public static function cents(string $amount): ?int
    {
        $clean = str_replace([',', ' ', '$', '€', '£', '¥', '₩'], '', trim($amount));

        return is_numeric($clean) && (float) $clean >= 0 ? (int) round((float) $clean * 100) : null;
    }

    public function hasNarrowing(): bool
    {
        return $this->query !== '' || $this->filter !== 'all' || $this->accountId !== '' || $this->categoryId !== '' || $this->tag !== ''
            || self::cents($this->minAmount) !== null || self::cents($this->maxAmount) !== null;
    }

    /**
     * @return list<Txn>
     */
    /**
     * Entries that look like a charge of a recurring rule, by id => rule name.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function recurring(): array
    {
        $history = new \App\Tallora\Recurring\RuleHistory($this->ledger);
        $out = [];

        foreach ($this->ledger->bills() as $rule) {
            foreach ($history->charges($rule, PHP_INT_MAX) as $t) {
                $out[$t->id] ??= $rule->name;
            }
        }

        return $out;
    }

    /**
     * Tag names by entry id, for the chips on each row and for search.
     *
     * @return array<string, list<string>>
     */
    #[Computed]
    public function tagsByEntry(): array
    {
        $out = [];

        \Illuminate\Support\Facades\DB::table('tag_transaction')
            ->join('tags', 'tags.id', '=', 'tag_transaction.tag_id')
            ->join('transactions', 'transactions.id', '=', 'tag_transaction.transaction_id')
            ->where('tags.organization_id', Auth::user()->organization()->id)
            ->orderBy('tags.name')
            ->get(['transactions.client_id', 'tags.name'])
            ->each(function ($row) use (&$out) {
                $out[$row->client_id][] = $row->name;
            });

        return $out;
    }

    /**
     * Entries with photos or documents attached.
     *
     * @return array<string, true>
     */
    #[Computed]
    public function withFiles(): array
    {
        return \App\Models\Transaction::query()
            ->where('organization_id', Auth::user()->organization()->id)
            ->whereHas('attachments')
            ->pluck('client_id')
            ->mapWithKeys(fn ($id) => [$id => true])
            ->all();
    }

    /**
     * Entries someone asked about that nobody has answered yet.
     *
     * @return array<string, true>
     */
    #[Computed]
    public function needsLook(): array
    {
        return \App\Models\Transaction::query()
            ->where('organization_id', Auth::user()->organization()->id)
            ->whereNotNull('needs_look_at')
            ->pluck('client_id')
            ->mapWithKeys(fn ($id) => [$id => true])
            ->all();
    }

    #[Computed]
    public function matching(): array
    {
        $ledger = $this->ledger;
        $q = mb_strtolower(trim($this->query));
        $tags = $q === '' && $this->tag === '' ? [] : $this->tagsByEntry;

        $min = self::cents($this->minAmount);
        $max = self::cents($this->maxAmount);

        return array_values(array_filter($ledger->txns(), function (Txn $t) use ($ledger, $q, $tags, $min, $max) {
            $kindMatches = match ($this->filter) {
                'out' => $t->kind === TransactionKind::Expense,
                'in' => $t->kind === TransactionKind::Income,
                'transfers' => $t->kind === TransactionKind::Transfer,
                default => true,
            };

            if (! $kindMatches
                || ($this->accountId !== '' && $t->accountId !== $this->accountId)
                || ($this->categoryId === self::UNCATEGORIZED && ($t->categoryId !== null || $t->transferId !== null))
                || ($this->categoryId !== '' && $this->categoryId !== self::UNCATEGORIZED && $t->categoryId !== $this->categoryId)
                || ($this->tag !== '' && ! in_array($this->tag, $tags[$t->id] ?? [], true))
                || ($min !== null && abs($t->amountCents) < $min)
                || ($max !== null && abs($t->amountCents) > $max)) {
                return false;
            }

            // What a person would type: the note, the category, the account or a tag.
            return $q === ''
                || str_contains(mb_strtolower($t->note), $q)
                || str_contains(mb_strtolower($ledger->categoryName($t->categoryId)), $q)
                || str_contains(mb_strtolower($ledger->account($t->accountId)?->name ?? ''), $q)
                || array_any($tags[$t->id] ?? [], fn (string $tag) => str_contains($tag, ltrim($q, '#')));
        }));
    }

    /**
     * The shown entries grouped by day. A day's net leaves transfers out: a
     * transfer nets to zero across the two accounts.
     *
     * @return list<array{date: \DateTimeImmutable, entries: list<Txn>, net: int}>
     */
    public function days(): array
    {
        $days = [];

        foreach (array_slice($this->matching, 0, $this->limit) as $t) {
            $key = Day::encode($t->date);
            $days[$key] ??= ['date' => $t->date, 'entries' => [], 'net' => 0];
            $days[$key]['entries'][] = $t;

            if ($t->transferId === null) {
                $days[$key]['net'] += $t->amountCents;
            }
        }

        return array_values($days);
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = auth()->user()->organization()->currency_symbol;
    $total = count($this->matching);
    $days = $this->days();
    $selectedCount = count($selected);
    $shown = array_slice($this->matching, 0, $this->limit);
    $allShownTicked = $shown !== [] && array_diff(array_map(fn ($t) => $t->id, $shown), $selected) === [];
@endphp

<div class="mx-auto flex w-full max-w-6xl flex-col gap-6">
    <div class="flex items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Activity') }}</flux:heading>
            <flux:text class="mt-1" data-test="match-count">{{ Format::plural($total, 'entry', 'entries') }}</flux:text>
        </div>

        <div class="flex items-center gap-2">
            @if ($shown !== [] || $selecting)
                <flux:button :variant="$selecting ? 'primary' : 'filled'" :icon="$selecting ? 'check' : 'check-circle'" wire:click="toggleSelecting" data-test="activity-selecting">
                    {{ $selecting ? __('Done') : __('Select') }}
                </flux:button>
            @endif
            <flux:button variant="primary" icon="plus" x-on:click="$dispatch('open-entry')" data-test="add-entry">
                {{ __('Add entry') }}
            </flux:button>
        </div>
    </div>

    <div class="flex items-start gap-8">
        {{-- Filters, down the left like the Settings pages. --}}
        <aside class="sticky top-4 w-64 shrink-0 space-y-5" data-test="activity-filters">
            <flux:input wire:model.live.debounce.300ms="query" size="sm" icon="magnifying-glass" :placeholder="__('Search')" :aria-label="__('Search notes, categories, accounts, tags')" clearable data-test="activity-search" />

            <flux:radio.group wire:model.live="filter" variant="segmented" size="sm" :label="__('Type')" data-test="activity-filter">
                <flux:radio value="all" :label="__('All')" />
                <flux:radio value="out" :label="__('Out')" />
                <flux:radio value="in" :label="__('In')" />
                <flux:radio value="transfers" :label="__('Transfers')" />
            </flux:radio.group>

            <flux:select wire:model.live="accountId" size="sm" :label="__('Account')" data-test="activity-account">
                <flux:select.option value="">{{ __('Every account') }}</flux:select.option>
                @foreach ($ledger->accounts() as $account)
                    <flux:select.option :value="$account->id">{{ $account->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="categoryId" size="sm" :label="__('Category')" data-test="activity-category">
                <flux:select.option value="">{{ __('Every category') }}</flux:select.option>
                <flux:select.option value="none">{{ __('Uncategorized') }}</flux:select.option>
                @foreach ($ledger->categories() as $category)
                    <flux:select.option :value="$category->id">{{ $category->name }}{{ $category->hidden ? ' · '.__('hidden') : '' }}</flux:select.option>
                @endforeach
            </flux:select>

            @php
                $tagNames = auth()->user()->organization()->tags()->orderBy('name')->pluck('name');
            @endphp
            @if ($tagNames->isNotEmpty() || $tag !== '')
                <flux:select wire:model.live="tag" size="sm" :label="__('Tag')" data-test="activity-tag">
                    <flux:select.option value="">{{ __('Any tag') }}</flux:select.option>
                    @foreach ($tagNames as $tagName)
                        <flux:select.option :value="$tagName">#{{ $tagName }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif

            <flux:field data-test="activity-amount">
                <flux:label>{{ __('Amount') }}</flux:label>
                <div class="flex items-center gap-2">
                    <flux:input wire:model.live.debounce.400ms="minAmount" size="sm" inputmode="decimal" :placeholder="__('Min :s', ['s' => $symbol])" :aria-label="__('Smallest amount')" data-test="activity-min" />
                    <span class="text-zinc-400">–</span>
                    <flux:input wire:model.live.debounce.400ms="maxAmount" size="sm" inputmode="decimal" :placeholder="__('Max :s', ['s' => $symbol])" :aria-label="__('Largest amount')" data-test="activity-max" />
                </div>
            </flux:field>

            @if ($this->hasNarrowing())
                <flux:button size="sm" variant="ghost" icon="x-mark" class="w-full" wire:click="clearNarrowing" data-test="activity-clear">{{ __('Clear filters') }}</flux:button>
            @endif
        </aside>

        <div class="flex min-w-0 flex-1 flex-col gap-6">
    @if ($selecting && $shown !== [])
        <div @class([
            'sticky top-0 z-10 flex flex-wrap items-center gap-3 rounded-lg px-3 py-2',
            'bg-zinc-900 text-white shadow-lg dark:bg-zinc-100 dark:text-zinc-900' => $selectedCount > 0,
        ]) data-test="bulk-bar">
            <label class="flex cursor-pointer items-center gap-2 text-sm">
                <input type="checkbox" class="size-4 rounded" wire:click="toggleShown" @checked($allShownTicked) data-test="bulk-toggle-shown">
                @if ($selectedCount > 0)
                    <span class="font-medium" data-test="bulk-count">{{ __(':count selected', ['count' => $selectedCount]) }}</span>
                @else
                    <span class="text-zinc-500 dark:text-zinc-400">{{ __('Select all shown') }}</span>
                @endif
            </label>

            @if ($selectedCount > 0)
                <div class="ms-auto flex flex-wrap items-center gap-2 text-zinc-900">
                    <select wire:model="bulkCategoryId" class="h-8 rounded-md border-0 bg-white px-2 text-sm" aria-label="{{ __('Category') }}" data-test="bulk-category">
                        <option value="">{{ __('Category…') }}</option>
                        <optgroup label="{{ __('Spending') }}">
                            @foreach ($ledger->categories() as $category)
                                @unless ($category->isIncome)
                                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @endunless
                            @endforeach
                        </optgroup>
                        <optgroup label="{{ __('Income') }}">
                            @foreach ($ledger->categories() as $category)
                                @if ($category->isIncome)
                                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @endif
                            @endforeach
                        </optgroup>
                    </select>
                    <flux:button size="sm" wire:click="bulkCategorize" data-test="bulk-categorize">{{ __('Set category') }}</flux:button>

                    <select wire:model="bulkAccountId" class="h-8 rounded-md border-0 bg-white px-2 text-sm" aria-label="{{ __('Account') }}" data-test="bulk-account">
                        <option value="">{{ __('Account…') }}</option>
                        @foreach ($ledger->liveAccounts() as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </select>
                    <flux:button size="sm" wire:click="bulkMoveAccount" data-test="bulk-account-apply">{{ __('Move') }}</flux:button>

                    @if ($selectedCount === 2)
                        <flux:button size="sm" icon="arrows-right-left" wire:click="bulkLink" data-test="bulk-link">{{ __('Link as transfer') }}</flux:button>
                    @endif

                    <flux:button size="sm" variant="danger" icon="trash" wire:click="bulkDelete"
                        wire:confirm="{{ __('Delete :count? A ticked transfer is deleted with its other half. This cannot be undone.', ['count' => Format::plural($selectedCount, 'entry', 'entries')]) }}"
                        data-test="bulk-delete">{{ __('Delete') }}</flux:button>

                    <button type="button" class="px-2 text-sm text-white underline-offset-2 hover:underline dark:text-zinc-900" wire:click="clearSelection" data-test="bulk-clear">{{ __('Cancel') }}</button>
                </div>
            @endif
        </div>
        @error('bulkCategoryId') <flux:text class="-mt-4 text-sm text-red-600">{{ $message }}</flux:text> @enderror
        @error('bulkAccountId') <flux:text class="-mt-4 text-sm text-red-600">{{ $message }}</flux:text> @enderror
    @endif

    @forelse ($days as $day)
        <section wire:key="day-{{ Day::encode($day['date']) }}">
            <div class="mb-1 flex items-baseline justify-between px-1">
                <flux:heading size="sm">
                    {{ Format::relativeDay($day['date'], $ledger->today) }}
                    <span class="ms-1 font-normal text-zinc-500 dark:text-zinc-400">{{ Format::fullDate($day['date']) }}</span>
                </flux:heading>
                @if ($day['net'] !== 0)
                    <span class="text-xs tabular-nums text-zinc-500 dark:text-zinc-400">{{ Format::money($day['net'], $symbol, true) }}</span>
                @endif
            </div>
            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                @foreach ($day['entries'] as $txn)
                    <div class="flex items-center" wire:key="txn-{{ $txn->id }}">
                    @if ($selecting)
                        <label class="flex cursor-pointer items-center self-stretch ps-4 pe-1">
                            <input type="checkbox" class="size-4 rounded" wire:model.live="selected" value="{{ $txn->id }}" aria-label="{{ __('Select') }}" data-test="activity-select">
                        </label>
                    @endif
                    <button type="button" class="block min-w-0 flex-1 text-left" x-on:click="$dispatch('open-entry', { id: @js($txn->id) })" data-test="activity-row">
                        <x-ledger.row
                            :title="$txn->note !== '' ? $txn->note : ($txn->transferId ? __('Transfer') : $ledger->categoryName($txn->categoryId))"
                            :subtitle="($txn->transferId ? __('Transfer') : $ledger->categoryName($txn->categoryId)).' · '.($ledger->account($txn->accountId)?->name ?? '')"
                            :cents="$txn->amountCents"
                            :symbol="$symbol"
                            :neutral="$txn->transferId !== null"
                            :hue="$ledger->category($txn->categoryId)?->hueIndex"
                            :icon="$txn->transferId ? 'arrows-right-left' : null"
                            :tags="$this->tagsByEntry[$txn->id] ?? []"
                            :marks="array_values(array_filter([
                                isset($this->needsLook[$txn->id]) ? ['flag', __('Needs a look')] : null,
                                isset($this->withFiles[$txn->id]) ? ['paper-clip', __('Has photos or documents')] : null,
                                isset($this->recurring[$txn->id]) ? ['arrow-path', __('Recurring: :name', ['name' => $this->recurring[$txn->id]])] : null,
                            ]))"
                        />
                    </button>
                    </div>
                @endforeach
            </flux:card>
        </section>
    @empty
        <flux:card data-test="activity-empty">
            <flux:text>
                {{ $this->hasNarrowing() ? __('Nothing matches. Try clearing the filters.') : __('Nothing entered yet. Press Add entry to put something in.') }}
            </flux:text>
        </flux:card>
    @endforelse

    @if ($total > $this->limit)
        <div class="flex justify-center">
            <flux:button wire:click="showMore" data-test="activity-more">
                {{ __('Show more (:count left)', ['count' => $total - $this->limit]) }}
            </flux:button>
        </div>
    @endif

    {{-- Keyed so a refresh of the page never redraws the open dialog. --}}
    <livewire:ledger.entry-form wire:key="entry-form" />
        </div>
    </div>
</div>
