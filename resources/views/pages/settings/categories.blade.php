<?php

use App\Actions\Tallora\DeleteCategory;
use App\Actions\Tallora\SeedStarterLedger;
use App\Actions\Tallora\UpsertCategory;
use App\Livewire\LedgerComponent;
use App\Tallora\ClientId;
use App\Tallora\Format;
use Flux\Flux;
use Livewire\Attributes\Title;

/**
 * What entries are filed under. Spending and income categories are kept
 * apart, so a salary can never land in a spending envelope.
 */
new #[Title('Categories')] class extends LedgerComponent {
    /** Sees hidden categories, to count their entries and manage them. */
    protected bool $withHidden = true;

    /** The app's twelve category colors. */
    public const HUES = 12;

    public ?string $categoryId = null;
    public string $name = '';
    public int $hueIndex = 0;
    public bool $isIncome = false;
    public bool $hidden = false;
    public string $description = '';

    public function create(bool $income = false): void
    {
        $this->resetErrorBag();
        $this->reset('categoryId', 'name', 'hidden', 'description');
        $this->isIncome = $income;
        // The next color along, so neighbours in the list are told apart.
        $this->hueIndex = count($this->ledger->categories()) % self::HUES;

        Flux::modal('category')->show();
    }

    public function edit(string $id): void
    {
        $category = $this->ledger->category($id);

        if ($category === null) {
            return;
        }

        $this->resetErrorBag();
        $this->categoryId = $category->id;
        $this->name = $category->name;
        $this->hueIndex = $category->hueIndex;
        $this->isIncome = $category->isIncome;
        $this->hidden = $category->hidden;
        $this->description = $category->description ?? '';

        Flux::modal('category')->show();
    }

    public function save(): void
    {
        $input = $this->validateFor([
            'name' => trim($this->name),
            'hueIndex' => $this->hueIndex,
            'isIncome' => $this->isIncome,
            'hidden' => $this->hidden,
            'description' => trim($this->description),
        ], UpsertCategory::rules());

        (new UpsertCategory)->handle($this->user(), $this->categoryId ?? ClientId::next('cat'), $input);

        Flux::modal('category')->close();
        Flux::toast(variant: 'success', text: $this->categoryId ? __('Category saved.') : __('Category added.'));
        $this->ledgerChanged();
    }

    /**
     * The default categories, for a ledger that has none.
     */
    public function addDefaults(): void
    {
        if ((new SeedStarterLedger)->categoriesOnly($this->user())) {
            Flux::toast(variant: 'success', text: __('Added :count categories. Rename or remove any you do not need.', ['count' => count(SeedStarterLedger::CATEGORIES)]));
            $this->ledgerChanged();
        }
    }

    public function delete(): void
    {
        if ($this->categoryId === null) {
            return;
        }

        (new DeleteCategory)->handle($this->user(), $this->categoryId);

        Flux::modal('category')->close();
        Flux::toast(text: __('Category deleted. Its entries stay, uncategorized.'));
        $this->ledgerChanged();
    }

    /**
     * @return array<string, int> Category id => how many entries are filed under it.
     */
    public function usage(): array
    {
        $counts = [];

        foreach ($this->ledger->data->txns as $t) {
            if ($t->categoryId !== null) {
                $counts[$t->categoryId] = ($counts[$t->categoryId] ?? 0) + 1;
            }
        }

        return $counts;
    }
}; ?>

@php
    $ledger = $this->ledger;
    $usage = $this->usage();
    $groups = [
        [__('Spending'), array_values(array_filter($ledger->categories(), fn ($c) => ! $c->isIncome)), false],
        [__('Income'), array_values(array_filter($ledger->categories(), fn ($c) => $c->isIncome)), true],
    ];
    $hasEnvelope = $categoryId !== null && collect($ledger->envelopes())->contains(fn ($e) => $e->categoryId === $categoryId);
@endphp

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Categories')" :subheading="__('A category is what an entry was for. Spending categories can each have a budget on Budgets; income categories never count as spending.')" :wide="true">
        <div class="space-y-6">
            @if ($ledger->categories() === [])
                @php
                    $defaults = array_map(fn ($c) => $c[0], SeedStarterLedger::CATEGORIES);
                @endphp
                <flux:callout icon="tag" data-test="category-defaults">
                    <flux:callout.heading>{{ __('Start with the default categories?') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('You have no categories yet, so entries cannot be filed and there is nothing to budget for. Kippan can add a common set:') }}
                        <span class="font-medium">{{ implode(', ', $defaults) }}</span>.
                        {{ __('You can rename or remove any of them afterwards.') }}
                    </flux:callout.text>
                    <x-slot name="actions">
                        <flux:button variant="primary" size="sm" wire:click="addDefaults" data-test="category-defaults-add">{{ __('Add default categories') }}</flux:button>
                        <flux:button variant="ghost" size="sm" wire:click="create(false)">{{ __('I’ll make my own') }}</flux:button>
                    </x-slot>
                </flux:callout>
            @endif

            @foreach ($groups as [$label, $list, $income])
                <div>
                    <div class="mb-2 flex items-center justify-between">
                        <flux:heading size="sm">{{ $label }}</flux:heading>
                        <flux:button size="sm" variant="ghost" icon="plus" wire:click="create({{ $income ? 'true' : 'false' }})" data-test="category-add-{{ $income ? 'income' : 'spending' }}">{{ __('Add') }}</flux:button>
                    </div>
                    <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                        @forelse ($list as $category)
                            <button type="button" wire:click="edit(@js($category->id))" wire:key="cat-{{ $category->id }}" class="flex w-full items-center gap-3 py-3 text-left" data-test="category-row">
                                <span class="size-2.5 rounded-full" style="background: {{ Format::hue($category->hueIndex) }}"></span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-medium">{{ $category->name }}</span>
                                    @if ($category->description)
                                        <span class="block truncate text-xs text-zinc-500 dark:text-zinc-400" data-test="category-row-description">{{ $category->description }}</span>
                                    @endif
                                </span>
                                @if ($category->hidden)
                                    <flux:badge size="sm" icon="eye-slash" data-test="category-hidden-badge">{{ __('Hidden') }}</flux:badge>
                                @endif
                                <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ Format::plural($usage[$category->id] ?? 0, 'entry', 'entries') }}</span>
                            </button>
                        @empty
                            <flux:text class="py-4">{{ __('None yet.') }}</flux:text>
                        @endforelse
                    </flux:card>
                </div>
            @endforeach
        </div>

        <flux:modal name="category" class="w-full max-w-md" data-test="category-modal">
            <form wire:submit="save" class="space-y-5">
                <flux:heading size="lg">{{ $categoryId ? __('Edit category') : __('New category') }}</flux:heading>

                <flux:input wire:model="name" :label="__('Name')" data-test="category-name" />
                <flux:textarea wire:model="description" rows="2" :label="__('Description')" :placeholder="__('What goes here, e.g. supermarket and farmers market, not eating out')" data-test="category-description" />

                <flux:field>
                    <flux:label>{{ __('Color') }}</flux:label>
                    <div class="flex flex-wrap gap-2">
                        @for ($i = 0; $i < 12; $i++)
                            <button type="button" wire:click="$set('hueIndex', {{ $i }})" wire:key="hue-{{ $i }}"
                                @class(['size-7 rounded-full ring-offset-2 dark:ring-offset-zinc-800', 'ring-2 ring-zinc-800 dark:ring-white' => $hueIndex === $i])
                                style="background: {{ Format::hue($i) }}" aria-label="{{ __('Color :n', ['n' => $i + 1]) }}"></button>
                        @endfor
                    </div>
                </flux:field>

                <flux:switch wire:model="isIncome" :label="__('This is money coming in')" data-test="category-income" />

                <flux:field variant="inline">
                    <flux:checkbox wire:model="hidden" data-test="category-hidden" />
                    <flux:label>{{ __('Hide from Today, Activity, Budgets and Insights') }}</flux:label>
                    <flux:description>{{ __('Its entries, budget and recurring bills are left out of every total, for example business spending on a personal card. Pick it in the Activity category filter to see them.') }}</flux:description>
                </flux:field>

                <div class="flex items-center gap-2">
                    @if ($categoryId)
                        <flux:button variant="ghost" icon="trash" wire:click="delete"
                            wire:confirm="{{ $hasEnvelope ? __('Delete this category? Its entries stay, uncategorized, and its budget is removed.') : __('Delete this category? Its entries stay, uncategorized.') }}"
                            data-test="category-delete">{{ __('Delete') }}</flux:button>
                    @endif
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="category-save">{{ $categoryId ? __('Save') : __('Add category') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    </x-pages::settings.layout>
</section>
