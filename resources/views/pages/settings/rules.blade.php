<?php

use App\Actions\Tallora\ApplyRules;
use App\Livewire\LedgerComponent;
use App\Models\EntryRule;
use App\Models\Tag;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;

/**
 * Rules that categorize and tag entries by their description, shared by
 * everyone in the organization. They run on every import, and on existing
 * entries when asked.
 */
new #[Title('Rules')] class extends LedgerComponent {
    protected bool $withHidden = true;

    public ?int $ruleId = null;
    public string $match = 'starts_with';
    public string $pattern = '';
    public string $accountId = '';
    public string $direction = 'any';
    public string $categoryId = '';
    public string $tagsText = '';

    /** @return Collection<int, EntryRule> */
    #[Computed]
    public function rules(): Collection
    {
        return $this->user()->organization()->entryRules()->with('account:id,client_id,name', 'category:id,client_id,name,is_income')->get();
    }

    /** How many entries the rule being written matches, as a preview. */
    #[Computed]
    public function preview(): ?int
    {
        if (trim($this->pattern) === '') {
            return null;
        }

        return ApplyRules::countMatches($this->draft(), $this->user()->organization());
    }

    public function create(): void
    {
        $this->reset('ruleId', 'match', 'pattern', 'accountId', 'direction', 'categoryId', 'tagsText');
        $this->resetValidation();
        Flux::modal('rule')->show();
    }

    public function edit(int $id): void
    {
        $rule = $this->find($id)->load('account:id,client_id', 'category:id,client_id');
        $this->ruleId = $rule->id;
        $this->match = $rule->match;
        $this->pattern = $rule->pattern;
        $this->accountId = $rule->account?->client_id ?? '';
        $this->direction = $rule->direction;
        $this->categoryId = $rule->category?->client_id ?? '';
        $this->tagsText = implode(', ', array_map(fn ($t) => '#'.$t, $rule->tags ?? []));
        $this->resetValidation();
        Flux::modal('rule')->show();
    }

    public function save(): void
    {
        $this->validate([
            'match' => ['required', Rule::in(array_keys(EntryRule::MATCHES))],
            'pattern' => ['required', 'string', 'max:100'],
            'direction' => ['required', Rule::in(array_keys(EntryRule::DIRECTIONS))],
            'accountId' => ['nullable', 'string'],
            'categoryId' => ['nullable', 'string'],
            'tagsText' => ['nullable', 'string', 'max:300'],
        ]);

        $draft = $this->draft();

        if ($draft->category_id === null && ($draft->tags ?? []) === []) {
            $this->addError('categoryId', __('Choose a category, add a tag, or both.'));

            return;
        }

        $category = $draft->category_id === null ? null : $this->user()->categories()->find($draft->category_id);

        if ($category !== null && $draft->direction !== 'any' && $category->is_income !== ($draft->direction === 'in')) {
            $this->addError('categoryId', $category->is_income
                ? __(':name is an income category; this rule is for spending.', ['name' => $category->name])
                : __(':name is a spending category; this rule is for income.', ['name' => $category->name]));

            return;
        }

        $organization = $this->user()->organization();

        if ($this->ruleId === null) {
            $draft->organization_id = $organization->id;
            $draft->position = (int) $organization->entryRules()->max('position') + 1;
            $draft->created_by = $this->user()->id;
            $draft->save();
        } else {
            $this->find($this->ruleId)->update($draft->only(['match', 'pattern', 'account_id', 'direction', 'category_id', 'tags']));
        }

        unset($this->rules);
        Flux::modal('rule')->close();
        Flux::toast(variant: 'success', text: __('Rule saved. It runs on your next import; use “Apply to existing entries” for the ones you have.'));
    }

    public function delete(): void
    {
        if ($this->ruleId !== null) {
            $this->find($this->ruleId)->delete();
        }

        unset($this->rules);
        Flux::modal('rule')->close();
    }

    /** Earlier rules are checked first: the first with a category wins. */
    public function move(int $id, int $by): void
    {
        $rules = $this->rules->values();
        $at = $rules->search(fn ($r) => $r->id === $id);

        if ($at === false || ! isset($rules[$at + $by])) {
            return;
        }

        $order = $rules->pluck('id')->all();
        [$order[$at], $order[$at + $by]] = [$order[$at + $by], $order[$at]];

        foreach ($order as $position => $ruleId) {
            EntryRule::query()->whereKey($ruleId)->update(['position' => $position + 1]);
        }

        unset($this->rules);
    }

    public function applyToExisting(): void
    {
        $counts = ApplyRules::for($this->user()->organization())->applyToExisting($this->user()->organization());

        Flux::toast(variant: 'success', text: __('Categorized :c and tagged :t. Categories you picked were left as they were.', [
            'c' => trans_choice('{0} no entries|{1} 1 entry|[2,*] :count entries', $counts['categorized'], ['count' => $counts['categorized']]),
            't' => trans_choice('{0} none|{1} 1 entry|[2,*] :count entries', $counts['tagged'], ['count' => $counts['tagged']]),
        ]));
        $this->ledgerChanged();
    }

    public function describe(EntryRule $rule): string
    {
        $when = __('Description :match “:pattern”', ['match' => __(EntryRule::MATCHES[$rule->match] ?? $rule->match), 'pattern' => $rule->pattern]);

        if ($rule->account) {
            $when .= ' · '.__('on :account', ['account' => $rule->account->name]);
        }

        if ($rule->direction !== 'any') {
            $when .= ' · '.mb_strtolower(__(EntryRule::DIRECTIONS[$rule->direction]));
        }

        return $when;
    }

    /** The rule as typed in the form, not saved. */
    private function draft(): EntryRule
    {
        $tags = [];

        foreach (preg_split('/[,\n]+/', $this->tagsText) ?: [] as $tag) {
            $tag = Tag::normalize($tag);

            if ($tag !== '' && ! in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }

        return new EntryRule([
            'match' => array_key_exists($this->match, EntryRule::MATCHES) ? $this->match : 'contains',
            'pattern' => trim($this->pattern),
            'account_id' => $this->accountId === '' ? null : $this->user()->accounts()->where('client_id', $this->accountId)->value('id'),
            'direction' => array_key_exists($this->direction, EntryRule::DIRECTIONS) ? $this->direction : 'any',
            'category_id' => $this->categoryId === '' ? null : $this->user()->categories()->where('client_id', $this->categoryId)->value('id'),
            'tags' => array_slice($tags, 0, 10),
        ]);
    }

    private function find(int $id): EntryRule
    {
        return $this->user()->organization()->entryRules()->findOrFail($id);
    }
}; ?>

@php
    $ledger = $this->ledger;
    $rules = $this->rules;
@endphp

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Rules')" :subheading="__('Categorize and tag entries automatically by their description, e.g. everything starting with “SQ *” goes under Eating out. Rules run on every import, for everyone in this organization.')" :wide="true">
        <div class="space-y-4">
            <div class="flex flex-wrap items-center gap-2">
                <flux:button variant="primary" icon="plus" wire:click="create" data-test="rules-add">{{ __('Add rule') }}</flux:button>
                @if ($rules->isNotEmpty())
                    <flux:button icon="play" wire:click="applyToExisting" wire:confirm="{{ __('Run every rule on your existing entries? Uncategorized entries get a rule’s category, and matching entries get its tags. Categories you picked stay.') }}" data-test="rules-apply">{{ __('Apply to existing entries') }}</flux:button>
                @endif
            </div>

            @if ($rules->isEmpty())
                <flux:card>
                    <flux:text>{{ __('No rules yet. Add one for something that comes up often: a store, a subscription, a Zelle to the babysitter.') }}</flux:text>
                </flux:card>
            @else
                <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700" data-test="rules-list">
                    @foreach ($rules as $i => $rule)
                        <div class="flex items-center gap-3 py-3" wire:key="rule-{{ $rule->id }}" data-test="rule-row">
                            <div class="flex flex-col">
                                <flux:button size="xs" variant="subtle" icon="chevron-up" wire:click="move({{ $rule->id }}, -1)" :disabled="$i === 0" :aria-label="__('Move up')" />
                                <flux:button size="xs" variant="subtle" icon="chevron-down" wire:click="move({{ $rule->id }}, 1)" :disabled="$i === $rules->count() - 1" :aria-label="__('Move down')" />
                            </div>
                            <button type="button" class="min-w-0 flex-1 text-left" wire:click="edit({{ $rule->id }})">
                                <div class="truncate text-sm font-medium">{{ $this->describe($rule) }}</div>
                                <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-sm text-zinc-500 dark:text-zinc-400">
                                    <span>→</span>
                                    @if ($rule->category)
                                        <flux:badge size="sm">{{ $rule->category->name }}</flux:badge>
                                    @endif
                                    @foreach ($rule->tags ?? [] as $tag)
                                        <flux:badge size="sm" color="indigo">#{{ $tag }}</flux:badge>
                                    @endforeach
                                </div>
                            </button>
                        </div>
                    @endforeach
                </flux:card>
                <flux:text size="sm">{{ __('Rules are checked from the top: the first matching rule with a category decides it, and every matching rule adds its tags. A category someone picked is never changed.') }}</flux:text>
            @endif
        </div>

        <flux:modal name="rule" class="w-full max-w-lg" data-test="rule-modal">
            <form wire:submit="save" class="space-y-5">
                <flux:heading size="lg">{{ $ruleId ? __('Edit rule') : __('Add rule') }}</flux:heading>

                <div class="space-y-3">
                    <flux:text class="font-medium">{{ __('When the description') }}</flux:text>
                    <div class="flex gap-2">
                        <div class="w-40 shrink-0">
                            <flux:select wire:model.live="match" data-test="rule-match">
                                @foreach (EntryRule::MATCHES as $value => $label)
                                    <flux:select.option :value="$value">{{ __($label) }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                        <flux:input wire:model.live.debounce.400ms="pattern" :placeholder="__('e.g. SQ * or NETFLIX')" data-test="rule-pattern" />
                    </div>
                    <flux:error name="pattern" />
                    <div class="grid grid-cols-2 gap-3">
                        <flux:select wire:model.live="accountId" :label="__('On')" data-test="rule-account">
                            <flux:select.option value="">{{ __('Any account') }}</flux:select.option>
                            @foreach ($ledger->accounts() as $account)
                                <flux:select.option :value="$account->id">{{ $account->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:select wire:model.live="direction" :label="__('For')" data-test="rule-direction">
                            @foreach (EntryRule::DIRECTIONS as $value => $label)
                                <flux:select.option :value="$value">{{ __($label) }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                    @if ($this->preview !== null)
                        <flux:text size="sm" data-test="rule-preview">{{ trans_choice('{0} Matches no entries yet.|{1} Matches 1 entry you have now.|[2,*] Matches :count entries you have now.', $this->preview, ['count' => $this->preview]) }}</flux:text>
                    @endif
                    <flux:text size="sm" class="text-zinc-500">{{ __('Checks the note and what the bank called it, never minding upper or lower case.') }}</flux:text>
                </div>

                <div class="space-y-3">
                    <flux:text class="font-medium">{{ __('Then') }}</flux:text>
                    <flux:select wire:model="categoryId" :label="__('Set the category')" data-test="rule-category">
                        <flux:select.option value="">{{ __('Leave the category') }}</flux:select.option>
                        @foreach ($ledger->categories() as $category)
                            <flux:select.option :value="$category->id">{{ $category->name }}{{ $category->isIncome ? ' · '.__('income') : '' }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="categoryId" />
                    <flux:input wire:model="tagsText" :label="__('Add tags')" :placeholder="__('e.g. #coffee, #work')" data-test="rule-tags" />
                </div>

                <div class="flex items-center gap-2">
                    @if ($ruleId)
                        <flux:button variant="subtle" icon="trash" wire:click="delete" wire:confirm="{{ __('Delete this rule? Entries it already changed stay as they are.') }}" :aria-label="__('Delete rule')" data-test="rule-delete" />
                    @endif
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="rule-save">{{ __('Save') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    </x-pages::settings.layout>
</section>
