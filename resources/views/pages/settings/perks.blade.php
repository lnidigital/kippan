<?php

use App\Enums\AccountKind;
use App\Livewire\LedgerComponent;
use App\Models\CardPerk;
use App\Tallora\Format;
use App\Tallora\Perks\BenefitsPage;
use App\Tallora\Perks\BenefitsReader;
use App\Tallora\Perks\CreditTracker;
use App\Tallora\Perks\PerksReadFailed;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;

/**
 * Card perks: each credit card's reward rates, statement credits and fee,
 * and how much of each credit is used this period.
 *
 * Perks are entered by hand, or read from the card's benefits (pasted text
 * or a link) and checked by the user before anything is saved.
 */
new #[Title('Card perks')] class extends LedgerComponent {
    // The perk form
    public ?int $perkId = null;
    public string $account = '';
    public string $kind = 'credit';
    public string $name = '';
    public string $rate = '';
    public string $category = '';
    public string $amount = '';
    public string $cadence = 'monthly';
    public string $merchant = '';
    public string $month = '';
    public string $notes = '';

    // Reading benefits
    public string $readAccount = '';
    public string $url = '';
    public string $pasted = '';
    public ?string $readError = null;
    public ?string $readCard = null;
    /** @var list<array<string, mixed>> */
    public array $drafts = [];
    /** @var list<int> */
    public array $picked = [];

    /** @return Collection<int, CardPerk> */
    #[Computed]
    public function perks(): Collection
    {
        return $this->user()->organization()->cardPerks()->orderBy('kind')->orderBy('name')->get();
    }

    /** @return list<\App\Tallora\Data\Account> */
    #[Computed]
    public function cards(): array
    {
        return array_values(array_filter($this->ledger->liveAccounts(), fn ($a) => $a->kind === AccountKind::Card));
    }

    /** @return list<\App\Tallora\Perks\CreditState> */
    #[Computed]
    public function credits(): array
    {
        return CreditTracker::states($this->ledger, $this->perks);
    }

    // ── The perk form ────────────────────────────────────────────────────────

    public function create(string $account, string $kind = 'credit'): void
    {
        $this->resetErrorBag();
        $this->reset('perkId', 'name', 'rate', 'category', 'amount', 'merchant', 'month', 'notes');
        $this->account = $account;
        $this->kind = in_array($kind, CardPerk::KINDS, true) ? $kind : 'credit';
        $this->cadence = 'monthly';

        Flux::modal('perk')->show();
    }

    public function edit(int $id): void
    {
        $perk = $this->find($id);
        $this->resetErrorBag();

        $this->perkId = $perk->id;
        $this->account = $perk->account_client_id;
        $this->kind = $perk->kind;
        $this->name = $perk->name;
        $this->rate = $perk->rate_bp !== null ? rtrim(rtrim(number_format($perk->rate_bp / 100, 2, '.', ''), '0'), '.') : '';
        $this->category = (string) $perk->category_client_id;
        $this->amount = $perk->amount_cents !== null ? Format::decimal($perk->amount_cents) : '';
        $this->cadence = $perk->cadence ?? 'monthly';
        $this->merchant = (string) $perk->merchant;
        $this->month = $perk->month !== null ? (string) $perk->month : '';
        $this->notes = (string) $perk->notes;

        Flux::modal('perk')->show();
    }

    public function save(): void
    {
        $this->validate([
            'account' => ['required', 'in:'.implode(',', array_map(fn ($a) => $a->id, $this->cards))],
            'kind' => ['required', 'in:'.implode(',', CardPerk::KINDS)],
            'name' => ['required', 'string', 'max:120'],
            'rate' => [$this->kind === 'reward' ? 'required' : 'nullable', 'numeric', 'gt:0', 'max:100'],
            'amount' => [$this->kind === 'reward' ? 'nullable' : 'required', 'string'],
            'cadence' => [$this->kind === 'credit' ? 'required' : 'nullable', 'in:'.implode(',', CardPerk::CADENCES)],
            'merchant' => ['nullable', 'string', 'max:60'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], ['rate' => __('rate'), 'amount' => __('amount')]);

        $cents = null;

        if ($this->kind !== 'reward') {
            $cents = Format::parseCents($this->amount, $this->symbol());

            if ($cents === null || $cents <= 0) {
                $this->addError('amount', __('Enter an amount, e.g. 15.00.'));

                return;
            }
        }

        $category = $this->kind !== 'fee' && $this->ledger->category($this->category) !== null ? $this->category : null;

        $values = [
            'account_client_id' => $this->account,
            'kind' => $this->kind,
            'name' => trim($this->name),
            'rate_bp' => $this->kind === 'reward' ? (int) round(((float) $this->rate) * 100) : null,
            'category_client_id' => $category,
            'amount_cents' => $cents,
            'cadence' => $this->kind === 'credit' ? $this->cadence : null,
            'merchant' => $this->kind === 'credit' ? (trim($this->merchant) ?: null) : null,
            'month' => $this->kind === 'fee' && $this->month !== '' ? (int) $this->month : null,
            'notes' => trim($this->notes) ?: null,
        ];

        if ($this->perkId !== null) {
            $this->find($this->perkId)->update($values);
        } else {
            $this->user()->organization()->cardPerks()->create($values);
        }

        unset($this->perks, $this->credits);
        Flux::modal('perk')->close();
        Flux::toast(variant: 'success', text: __('Perk saved.'));
    }

    public function delete(): void
    {
        if ($this->perkId === null) {
            return;
        }

        $this->find($this->perkId)->delete();
        unset($this->perks, $this->credits);
        Flux::modal('perk')->close();
        Flux::toast(text: __('Perk deleted.'));
    }

    private function find(int $id): CardPerk
    {
        /** @var CardPerk */
        return $this->user()->organization()->cardPerks()->findOrFail($id);
    }

    // ── Reading benefits ─────────────────────────────────────────────────────

    public function startReading(string $account): void
    {
        $this->reset('url', 'pasted', 'readError', 'readCard', 'drafts', 'picked');
        $this->readAccount = $account;

        Flux::modal('read-benefits')->show();
    }

    public function readLink(BenefitsPage $page, BenefitsReader $reader): void
    {
        $this->readError = null;

        try {
            $this->pasted = '';
            $this->present($reader->read($page->text(trim($this->url)), $this->categoryNames()));
        } catch (PerksReadFailed $e) {
            $this->readError = $e->getMessage();
        }
    }

    public function readText(BenefitsReader $reader): void
    {
        $this->readError = null;

        try {
            $this->present($reader->read($this->pasted, $this->categoryNames()));
        } catch (PerksReadFailed $e) {
            $this->readError = $e->getMessage();
        }
    }

    /**
     * @param  array{card: string|null, perks: list<array<string, mixed>>}  $result
     */
    private function present(array $result): void
    {
        if ($result['perks'] === []) {
            $this->readError = __('Kippan found no rewards, credits or fee in that text. Check it is the card\'s benefits page, or add perks by hand.');

            return;
        }

        $this->readCard = $result['card'];
        $this->drafts = $result['perks'];
        $this->picked = array_keys($result['perks']);
    }

    public function backToReading(): void
    {
        $this->reset('drafts', 'picked', 'readCard', 'readError');
    }

    public function saveDrafts(): void
    {
        if ($this->ledger->account($this->readAccount) === null) {
            return;
        }

        $byName = [];

        foreach ($this->ledger->categories() as $c) {
            $byName[mb_strtolower($c->name)] = $c->id;
        }

        $organization = $this->user()->organization();
        $saved = 0;

        foreach ($this->drafts as $i => $d) {
            if (! in_array($i, $this->picked, true)) {
                continue;
            }

            $organization->cardPerks()->create([
                'account_client_id' => $this->readAccount,
                'kind' => $d['kind'],
                'name' => $d['name'],
                'rate_bp' => $d['rate_bp'],
                'category_client_id' => $d['category'] !== null ? ($byName[mb_strtolower($d['category'])] ?? null) : null,
                'amount_cents' => $d['amount_cents'],
                'cadence' => $d['cadence'],
                'merchant' => $d['merchant'],
                'month' => $d['month'],
                'notes' => $d['notes'],
            ]);
            $saved++;
        }

        unset($this->perks, $this->credits);
        Flux::modal('read-benefits')->close();
        Flux::toast(variant: 'success', text: trans_choice('{1} Added 1 perk.|[2,*] Added :count perks.', $saved, ['count' => $saved]));
        $this->reset('url', 'pasted', 'readError', 'readCard', 'drafts', 'picked');
    }

    /** @return list<string> */
    private function categoryNames(): array
    {
        return array_map(fn ($c) => $c->name, $this->ledger->categories());
    }

    // ── Showing a perk ───────────────────────────────────────────────────────

    public function describe(CardPerk $perk): string
    {
        $symbol = $this->symbol();

        return match ($perk->kind) {
            'reward' => self::percent((int) $perk->rate_bp).' · '.($perk->category_client_id !== null ? $this->ledger->categoryName($perk->category_client_id) : __('everything else')),
            'credit' => Format::money((int) $perk->amount_cents, $symbol).' '.self::per((string) $perk->cadence).($perk->merchant ? ' · '.__('at :m', ['m' => $perk->merchant]) : ($perk->category_client_id ? ' · '.$this->ledger->categoryName($perk->category_client_id) : '')),
            'fee' => Format::money((int) $perk->amount_cents, $symbol).' '.__('a year').($perk->month ? ' · '.__('charged in :m', ['m' => date('F', mktime(0, 0, 0, $perk->month, 1))]) : ''),
            default => '',
        };
    }

    /** @param  array<string, mixed>  $d */
    public function describeDraft(array $d): string
    {
        $symbol = $this->symbol();

        return match ($d['kind']) {
            'reward' => self::percent((int) $d['rate_bp']).' · '.($d['category'] ?? ($d['everything_else'] ? __('everything else') : __('no matching category: pick one after saving'))),
            'credit' => Format::money((int) $d['amount_cents'], $symbol).' '.self::per((string) $d['cadence']).($d['merchant'] ? ' · '.__('at :m', ['m' => $d['merchant']]) : ($d['category'] ? ' · '.$d['category'] : '')),
            'fee' => Format::money((int) $d['amount_cents'], $symbol).' '.__('a year'),
            default => '',
        };
    }

    public static function percent(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.').'%';
    }

    public static function per(string $cadence): string
    {
        return match ($cadence) {
            'quarterly' => __('a quarter'),
            'semiannual' => __('every six months'),
            'yearly' => __('a year'),
            default => __('a month'),
        };
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = $this->symbol();
    $cards = $this->cards;
    $byCard = $this->perks->groupBy('account_client_id');
    $credits = $this->credits;
    $kindLabel = ['reward' => __('Rewards'), 'credit' => __('Credits'), 'fee' => __('Annual fee')];
    $canRead = BenefitsReader::configured();
@endphp

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Card perks')" :subheading="__('Your cards\' reward rates, statement credits and fees, and how much of each credit you have used, so none goes to waste.')" :wide="true">
        <div class="space-y-8">
            @if ($cards === [])
                <flux:card>
                    <flux:text>{{ __('Add your credit cards under Accounts first, with the type "Card". Their perks go here.') }}</flux:text>
                    <flux:button class="mt-4" :href="route('ledger.accounts')" wire:navigate icon="credit-card">{{ __('Go to Accounts') }}</flux:button>
                </flux:card>
            @endif

            @if ($credits !== [])
                <div data-test="perks-credits">
                    <flux:heading size="lg" class="mb-1">{{ __('Credits this period') }}</flux:heading>
                    <flux:text class="mb-3">{{ __('Matched from spending on each card: by the merchant in the entry\'s note, or by category.') }}</flux:text>
                    <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                        @foreach ($credits as $c)
                            <div class="py-3" wire:key="credit-{{ $c->perk->id }}" data-test="credit-row">
                                <div class="flex items-baseline justify-between gap-3">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2">
                                            <span class="truncate font-medium">{{ $c->perk->name }}</span>
                                            @if ($c->endingSoon())
                                                <flux:badge size="sm" color="amber" data-test="credit-ending">{{ __('Ends in :n days', ['n' => $c->daysLeft]) }}</flux:badge>
                                            @endif
                                        </div>
                                        <flux:text size="sm">{{ $c->cardName }} · {{ __('resets :date', ['date' => Format::shortDate($c->end->modify('+1 day'))]) }}</flux:text>
                                    </div>
                                    <div class="shrink-0 text-right">
                                        @if ($c->tracked)
                                            <div class="font-semibold tabular-nums" data-test="credit-left">{{ __(':left left', ['left' => Format::money($c->leftCents(), $symbol)]) }}</div>
                                            <flux:text size="sm" class="tabular-nums">{{ __(':used of :amount used', ['used' => Format::money(min($c->usedCents, $c->amountCents()), $symbol), 'amount' => Format::money($c->amountCents(), $symbol)]) }}</flux:text>
                                        @else
                                            <flux:text size="sm">{{ __('Add a merchant or category to track it') }}</flux:text>
                                        @endif
                                    </div>
                                </div>
                                @if ($c->tracked)
                                    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-700">
                                        <div class="h-full rounded-full {{ $c->fraction() >= 1 ? 'bg-emerald-500' : 'bg-indigo-500' }}" style="width: {{ round($c->fraction() * 100) }}%"></div>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </flux:card>
                </div>
            @endif

            @foreach ($cards as $card)
                @php($perks = $byCard->get($card->id, collect()))
                <div class="pt-2" wire:key="card-{{ $card->id }}" data-test="perks-card">
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <flux:heading size="lg" class="flex items-center gap-2"><flux:icon.credit-card class="size-5 text-zinc-400" /> {{ $card->name }}</flux:heading>
                        <div class="flex gap-2">
                            <flux:button size="sm" icon="sparkles" wire:click="startReading(@js($card->id))" data-test="perks-read">{{ __('Read benefits') }}</flux:button>
                            <flux:button size="sm" icon="plus" variant="ghost" wire:click="create(@js($card->id))" data-test="perks-add">{{ __('Add perk') }}</flux:button>
                        </div>
                    </div>
                    @if ($perks->isEmpty())
                        <flux:card>
                            <flux:text>{{ __('No perks yet. Read them from the card\'s benefits page, or add them one by one.') }}</flux:text>
                        </flux:card>
                    @else
                        <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                            @foreach (['credit', 'reward', 'fee'] as $kind)
                                @foreach ($perks->where('kind', $kind) as $perk)
                                    <button type="button" class="flex w-full items-center justify-between gap-3 py-3 text-left" wire:click="edit({{ $perk->id }})" wire:key="perk-{{ $perk->id }}" data-test="perk-row">
                                        <div class="min-w-0">
                                            <div class="truncate font-medium">{{ $perk->name }}</div>
                                            <flux:text size="sm" class="truncate">{{ $this->describe($perk) }}</flux:text>
                                        </div>
                                        <flux:badge size="sm" :color="match ($kind) { 'credit' => 'indigo', 'reward' => 'emerald', default => 'zinc' }">{{ $kindLabel[$kind] }}</flux:badge>
                                    </button>
                                @endforeach
                            @endforeach
                        </flux:card>
                    @endif
                </div>
            @endforeach
        </div>

        {{-- One perk, by hand --}}
        <flux:modal name="perk" class="w-full max-w-lg" data-test="perk-modal">
            <form wire:submit="save" class="space-y-5">
                <flux:heading size="lg">{{ $perkId ? __('Edit perk') : __('New perk') }}</flux:heading>

                <flux:radio.group wire:model.live="kind" variant="segmented" :label="__('Kind')">
                    <flux:radio value="credit" :label="__('Credit')" />
                    <flux:radio value="reward" :label="__('Reward')" />
                    <flux:radio value="fee" :label="__('Annual fee')" />
                </flux:radio.group>

                <flux:input wire:model="name" :label="__('Name')" :placeholder="match ($kind) { 'reward' => __('e.g. 3% on dining'), 'fee' => __('e.g. Annual fee'), default => __('e.g. Uber Cash') }" data-test="perk-name" />

                @if ($kind === 'reward')
                    <div class="grid grid-cols-2 gap-4">
                        <flux:input wire:model="rate" :label="__('Rate (%)')" inputmode="decimal" placeholder="3" data-test="perk-rate" />
                        <flux:select wire:model="category" :label="__('On')" data-test="perk-category">
                            <flux:select.option value="">{{ __('Everything else') }}</flux:select.option>
                            @foreach ($ledger->categories() as $c)
                                <flux:select.option :value="$c->id">{{ $c->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                    <flux:text size="sm">{{ __('For points or miles, enter the multiplier: 5X points is 5.') }}</flux:text>
                @else
                    <div class="grid grid-cols-2 gap-4">
                        <flux:input wire:model="amount" :label="__('Amount').' ('.$symbol.')'" inputmode="decimal" placeholder="15.00" data-test="perk-amount" />
                        @if ($kind === 'credit')
                            <flux:select wire:model="cadence" :label="__('Resets')" data-test="perk-cadence">
                                <flux:select.option value="monthly">{{ __('Every month') }}</flux:select.option>
                                <flux:select.option value="quarterly">{{ __('Every quarter') }}</flux:select.option>
                                <flux:select.option value="semiannual">{{ __('Every six months') }}</flux:select.option>
                                <flux:select.option value="yearly">{{ __('Every year') }}</flux:select.option>
                            </flux:select>
                        @else
                            <flux:select wire:model="month" :label="__('Charged in')" data-test="perk-month">
                                <flux:select.option value="">{{ __('Not sure') }}</flux:select.option>
                                @foreach (range(1, 12) as $m)
                                    <flux:select.option :value="$m">{{ date('F', mktime(0, 0, 0, $m, 1)) }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif
                    </div>
                    @if ($kind === 'credit')
                        <flux:input wire:model="merchant" :label="__('Merchant')" :placeholder="__('e.g. Uber')" :description="__('Entries on this card whose note contains this count toward the credit. Leave empty to count a category instead.')" data-test="perk-merchant" />
                        <flux:select wire:model="category" :label="__('Or category')" data-test="perk-credit-category">
                            <flux:select.option value="">{{ __('None') }}</flux:select.option>
                            @foreach ($ledger->categories() as $c)
                                <flux:select.option :value="$c->id">{{ $c->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                @endif

                <flux:input wire:model="notes" :label="__('Notes')" :placeholder="__('Optional')" />

                <div class="flex items-center gap-2">
                    @if ($perkId)
                        <flux:button variant="ghost" icon="trash" wire:click="delete" wire:confirm="{{ __('Delete this perk?') }}" data-test="perk-delete">{{ __('Delete') }}</flux:button>
                    @endif
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="perk-save">{{ $perkId ? __('Save') : __('Add perk') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- Read the benefits page --}}
        <flux:modal name="read-benefits" class="w-full max-w-2xl" data-test="read-modal">
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Read benefits') }}</flux:heading>
                    <flux:text class="mt-1">{{ __('For :card. Kippan picks out reward rates, statement credits and the annual fee; you check them before anything is saved.', ['card' => $ledger->account($readAccount)?->name ?? '']) }}</flux:text>
                </div>

                @if (! $canRead)
                    <flux:callout icon="information-circle" color="amber" data-test="read-unavailable">
                        <flux:callout.text>{{ __('Reading benefits is not set up on this server: it needs ANTHROPIC_API_KEY. You can still add perks by hand.') }}</flux:callout.text>
                    </flux:callout>
                @endif

                @if ($drafts === [])
                    <div class="space-y-2">
                        <flux:input wire:model="url" type="url" :label="__('Link to the benefits page')" placeholder="https://" data-test="read-url" />
                        <flux:text size="sm">{{ __('Public pages only: a page behind your bank\'s sign-in will not work. If a link fails, paste the text instead.') }}</flux:text>
                        <flux:button size="sm" wire:click="readLink" :disabled="! $canRead" data-test="read-link">
                            <span wire:loading.remove wire:target="readLink">{{ __('Read page') }}</span>
                            <span wire:loading wire:target="readLink">{{ __('Reading…') }}</span>
                        </flux:button>
                    </div>

                    <flux:separator :text="__('or')" />

                    <div class="space-y-2">
                        <flux:textarea wire:model="pasted" rows="8" :label="__('Paste the benefits text')" :placeholder="__('Open the card\'s benefits page while signed in, select all (Cmd/Ctrl + A), copy, and paste here.')" data-test="read-text" />
                        <flux:button size="sm" variant="primary" wire:click="readText" :disabled="! $canRead" data-test="read-paste">
                            <span wire:loading.remove wire:target="readText">{{ __('Read text') }}</span>
                            <span wire:loading wire:target="readText">{{ __('Reading…') }}</span>
                        </flux:button>
                    </div>

                    @if ($readError)
                        <flux:callout icon="exclamation-triangle" color="red" data-test="read-error">
                            <flux:callout.text>{{ $readError }}</flux:callout.text>
                        </flux:callout>
                    @endif
                @else
                    <div data-test="read-review">
                        <flux:heading size="sm">{{ $readCard ? __('Found on :card', ['card' => $readCard]) : __('Found') }}</flux:heading>
                        <flux:text size="sm" class="mb-2">{{ __('Untick anything you do not want. You can edit each perk after saving.') }}</flux:text>
                        <div class="divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                            @foreach ($drafts as $i => $d)
                                <label class="flex cursor-pointer items-start gap-3 px-3 py-2.5" wire:key="draft-{{ $i }}">
                                    <flux:checkbox wire:model.live="picked" :value="$i" class="mt-0.5" data-test="draft-check" />
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-center gap-2">
                                            <span class="font-medium">{{ $d['name'] }}</span>
                                            <flux:badge size="sm" :color="match ($d['kind']) { 'credit' => 'indigo', 'reward' => 'emerald', default => 'zinc' }">{{ $kindLabel[$d['kind']] }}</flux:badge>
                                        </div>
                                        <flux:text size="sm">{{ $this->describeDraft($d) }}</flux:text>
                                        @if ($d['notes'])
                                            <flux:text size="sm" class="text-zinc-400">{{ $d['notes'] }}</flux:text>
                                        @endif
                                    </div>
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <div class="flex items-center gap-2">
                        <flux:button variant="ghost" wire:click="backToReading">{{ __('Back') }}</flux:button>
                        <flux:spacer />
                        <flux:button variant="primary" wire:click="saveDrafts" :disabled="$picked === []" data-test="read-save">
                            {{ trans_choice('{0} Add none|{1} Add 1 perk|[2,*] Add :count perks', count($picked), ['count' => count($picked)]) }}
                        </flux:button>
                    </div>
                @endif
            </div>
        </flux:modal>
    </x-pages::settings.layout>
</section>
