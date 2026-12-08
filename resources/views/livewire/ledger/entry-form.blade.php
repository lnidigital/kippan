<?php

use App\Actions\Tallora\AttachFile;
use App\Actions\Tallora\ConvertToTransfer;
use App\Actions\Tallora\TagEntry;
use App\Actions\Tallora\PostComment;
use App\Actions\Tallora\DeleteTransaction;
use App\Actions\Tallora\DeleteTransfer;
use App\Actions\Tallora\SaveTransfer;
use App\Actions\Tallora\UpsertBillRule;
use App\Enums\Cadence;
use App\Actions\Tallora\UpsertTransaction;
use App\Enums\TransactionKind;
use App\Models\Transaction;
use App\Models\TransactionAttachment;
use App\Models\TransactionComment;
use App\Models\User;
use App\Tallora\ClientId;
use App\Tallora\Data\Txn;
use App\Tallora\Day;
use App\Tallora\Format;
use App\Tallora\Ledger;
use App\Tallora\LedgerRules;
use App\Tallora\Mentions;
use App\Tallora\Today;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Adding or changing an entry: the app's keypad screen as a dialog.
 *
 * Opened with the `open-entry` browser event, with an `id` to open an existing
 * entry. Saves through the same actions as the API, then announces
 * `ledger-changed` so the page under it works its figures out again.
 *
 * An existing entry opens as its details first; Edit turns the dialog into
 * the form.
 *
 * Like the app, a transfer is entered as a pair and is not edited afterwards:
 * it can only be deleted, which removes both halves.
 */
new class extends Component {
    use WithFileUploads;

    /** The app id of the entry being changed, or null for a new one. */
    public ?string $editingId = null;

    /** The transfer being shown, when the entry opened is half of one. */
    public ?string $transferId = null;

    /** Showing an existing entry's details, before Edit is pressed. */
    public bool $viewing = false;

    /**
     * After an edit sets a category: other uncategorized entries with the
     * same note, offered the same category.
     *
     * @var array{categoryId: string, category: string, note: string, ids: list<string>, message: string}|null
     */
    public ?array $sameNote = null;

    /**
     * Files being attached from the details view; saved as soon as they are
     * picked.
     *
     * @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile>
     */
    public array $uploads = [];

    /** The tag being typed in the details view. */
    public string $tag = '';

    /**
     * Which of the offered entries are ticked: all of them to start with, so
     * one that is not really the same shop can be left out.
     *
     * @var list<string>
     */
    public array $sameNoteChecked = [];

    /**
     * Whether something was changed from the details view. The page behind is
     * refreshed when the dialog closes rather than at once: refreshing it while
     * the dialog is open can redraw the page and close the dialog.
     */
    public bool $dirty = false;

    /** A comment being written in the details. */
    public string $comment = '';

    public string $kind = 'expense';
    public string $amount = '';
    public string $date = '';
    public ?string $accountId = null;
    public ?string $toAccountId = null;
    public ?string $categoryId = null;
    public string $note = '';

    /** Also save a recurring rule, so Kippan expects this again. */
    public bool $repeats = false;

    /** weekly, monthly or yearly. */
    public string $cadence = 'monthly';

    #[Computed]
    public function ledger(): Ledger
    {
        return Today::ledger($this->user());
    }

    #[On('open-entry')]
    public function open(?string $id = null): void
    {
        unset($this->ledger);
        $this->resetErrorBag();
        unset($this->comments);
        $this->closed();
        $this->reset('tag', 'uploads', 'sameNote', 'sameNoteChecked', 'editingId', 'transferId', 'viewing', 'comment', 'amount', 'note', 'toAccountId', 'repeats', 'cadence');

        $ledger = $this->ledger;
        $existing = $id === null ? null : $this->find($id);

        if ($existing !== null) {
            $this->editingId = $existing->id;
            $this->transferId = $existing->transferId;
            $this->viewing = true;
            $this->kind = $existing->kind->value;
            $this->amount = $this->decimal(abs($existing->amountCents));
            $this->date = Day::encode($existing->date);
            $this->accountId = $existing->accountId;
            $this->categoryId = $existing->categoryId;
            $this->note = $existing->note;

            if ($existing->transferId !== null) {
                // Show the pair the way it was entered: from the outgoing half to the incoming one.
                foreach ($ledger->txns() as $t) {
                    if ($t->transferId !== $existing->transferId) {
                        continue;
                    }

                    if ($t->amountCents < 0) {
                        $this->accountId = $t->accountId;
                    } else {
                        $this->toAccountId = $t->accountId;
                    }
                }
            }
        } else {
            $this->kind = 'expense';
            $this->date = Day::encode($ledger->today);
            $this->accountId = $this->recentAccount();
            $this->categoryId = $this->recentSpendCategory();
            $this->toAccountId = $this->otherAccount();
        }

        Flux::modal('entry')->show();
    }

    public function updatedKind(string $value): void
    {
        // A category from the other side of the ledger would be silently wrong.
        if ($value === 'transfer') {
            $original = $this->editingId === null ? null : $this->find($this->editingId);

            if ($original !== null && $original->amountCents > 0) {
                // Money received here: it arrived from somewhere else.
                $this->toAccountId = $original->accountId;
                $this->accountId = $this->otherAccount();
            } else {
                $this->toAccountId = $this->otherAccount();
            }

            return;
        }

        $ids = array_map(fn ($c) => $c->id, $this->pickableCategories());

        if (! in_array($this->categoryId, $ids, true)) {
            $this->categoryId = $ids[0] ?? null;
        }
    }

    public function save(): void
    {
        if ($this->transferId !== null) {
            return;
        }

        $user = $this->user();
        $cents = $this->cents();

        if ($cents === null) {
            throw ValidationException::withMessages(['amount' => __('Enter an amount, like 12.50.')]);
        }

        $note = trim($this->note);
        $categoryBefore = $this->editingId !== null ? $this->find($this->editingId)?->categoryId : null;

        try {
            if ($this->kind === 'transfer') {
                $input = Validator::make([
                    'date' => $this->date,
                    'fromAccountId' => $this->accountId,
                    'toAccountId' => $this->toAccountId,
                    'amountCents' => $cents,
                    'note' => $note,
                    'fromTransactionId' => ClientId::next('txn'),
                    'toTransactionId' => ClientId::next('txn'),
                ], SaveTransfer::rules($user), [
                    'toAccountId.different' => __('Pick two different accounts.'),
                ])->validate();

                if ($this->editingId !== null) {
                    unset($input['fromTransactionId'], $input['toTransactionId']);
                    $here = $this->find($this->editingId)?->accountId;
                    $there = $here === $input['fromAccountId'] ? $input['toAccountId'] : $input['fromAccountId'];

                    (new ConvertToTransfer)->handle($user, $this->editingId, $input);
                    $this->finish(__('Now a transfer. The other side was added to :account.', ['account' => $this->ledger->account($there)?->name ?? '']));

                    return;
                }

                (new SaveTransfer)->handle($user, ClientId::next('xfer'), $input);
            } else {
                $input = Validator::make([
                    'date' => $this->date,
                    'accountId' => $this->accountId,
                    'amountCents' => $this->kind === 'income' ? $cents : -$cents,
                    'kind' => $this->kind,
                    'categoryId' => $this->categoryId,
                    'note' => $note,
                ], array_merge(UpsertTransaction::rules($user), ['categoryId' => ['required', 'string', LedgerRules::owned($user, 'categories')]]), [
                    'categoryId.required' => __('Pick a category.'),
                ])->validate();

                $rule = $this->repeats ? $this->ruleInput($input) : null;

                if ($rule !== null) {
                    Validator::make($rule, UpsertBillRule::rules($user, $rule))->validate();
                }

                DB::transaction(function () use ($user, $input, $rule) {
                    (new UpsertTransaction)->handle($user, $this->editingId ?? ClientId::next('txn'), $input);

                    if ($rule !== null) {
                        (new UpsertBillRule)->handle($user, ClientId::next('bill'), $rule);
                    }
                });

                if ($rule !== null) {
                    $this->finish(__(':entry It repeats :when; Kippan will set the money aside for it.', [
                        'entry' => $this->editingId === null ? __('Entry added.') : __('Entry saved.'),
                        'when' => mb_strtolower($this->repeatDescription()),
                    ]));

                    return;
                }
            }
        } catch (ValidationException $e) {
            throw ValidationException::withMessages($this->fieldErrors($e->errors()));
        }

        $message = $this->editingId === null ? __('Entry added.') : __('Entry saved.');

        if ($this->editingId !== null && $this->categoryId !== null && $this->categoryId !== $categoryBefore
            && $this->offerSameNote($note, $message)) {
            return;
        }

        $this->finish($message);
    }

    /**
     * Earlier entries with the same note as the one being viewed, newest
     * first: the last few times at this shop, say.
     *
     * @return list<Txn>
     */
    public function earlierSameNote(int $limit = 10): array
    {
        $key = mb_strtolower(trim($this->note));
        $entry = $this->ledger->txn($this->editingId);

        if ($key === '' || $entry === null) {
            return [];
        }

        $out = [];

        foreach ($this->ledger->txns() as $t) {
            if ($t->id === $entry->id
                || $t->transferId !== null
                || $t->date > $entry->date
                || mb_strtolower(trim($t->note)) !== $key) {
                continue;
            }

            $out[] = $t;

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Whether other uncategorized entries share this entry's note; if so the
     * dialog asks about them before closing.
     */
    private function offerSameNote(string $note, string $message): bool
    {
        $category = $this->ledger->category($this->categoryId);

        if ($note === '' || $category === null) {
            return false;
        }

        $key = mb_strtolower($note);
        $ids = [];

        foreach ($this->ledger->txns() as $t) {
            if ($t->id !== $this->editingId
                && $t->categoryId === null
                && $t->transferId === null
                && $t->kind->value === $this->kind
                && mb_strtolower(trim($t->note)) === $key) {
                $ids[] = $t->id;
            }
        }

        if ($ids === []) {
            return false;
        }

        // The page behind is refreshed when the question is answered (finish):
        // refreshing it now can redraw the page under the open dialog and close
        // it, as happened on Activity with a category filter on.
        $this->sameNote = ['categoryId' => $category->id, 'category' => $category->name, 'note' => $note, 'ids' => $ids, 'message' => $message];
        $this->sameNoteChecked = $ids;

        return true;
    }

    /**
     * Account or category changed straight from the details view, without the
     * edit form. Saved at once; a new category offers the same to other
     * uncategorized entries with this note, as the form does.
     */
    public function updatedAccountId(): void
    {
        $this->quickSave();
    }

    public function updatedCategoryId(): void
    {
        $this->quickSave(category: true);
    }

    private function quickSave(bool $category = false): void
    {
        if (! $this->viewing || $this->transferId !== null || $this->editingId === null) {
            return;
        }

        $t = $this->ledger->txn($this->editingId);

        if ($t === null || $t->transferId !== null) {
            return;
        }

        if ($this->categoryId === '') {
            $this->categoryId = null;
        }

        try {
            (new UpsertTransaction)->handle($this->user(), $t->id, [
                'date' => Day::encode($t->date),
                'accountId' => $this->accountId,
                'amountCents' => $t->amountCents,
                'kind' => $t->kind->value,
                'categoryId' => $this->categoryId,
                'note' => $t->note,
                'isSample' => $t->isSample,
            ]);
        } catch (ValidationException $e) {
            $this->accountId = $t->accountId;
            $this->categoryId = $t->categoryId;
            Flux::toast(variant: 'danger', text: collect($e->errors())->flatten()->first() ?? __('That could not be saved.'));

            return;
        }

        $this->dirty = true;
        unset($this->ledger);

        $message = $category ? __('Category saved.') : __('Account saved.');

        if ($category && $this->offerSameNote(trim($t->note), $message)) {
            $this->sameNote['stay'] = true;

            return;
        }

        Flux::toast(variant: 'success', text: $message);
    }

    /** When the dialog closes: refresh the page if the details view changed anything. */
    public function closed(): void
    {
        if ($this->dirty) {
            $this->dirty = false;
            $this->dispatch('ledger-changed');
        }
    }

    /** Sets the offered entries to the same category, or leaves them. */
    public function applySameNote(bool $apply): void
    {
        $offer = $this->sameNote;

        if ($offer === null) {
            return;
        }

        $this->sameNote = null;
        $stay = $offer['stay'] ?? false;

        if (! $apply) {
            $stay ? Flux::toast(variant: 'success', text: $offer['message']) : $this->finish($offer['message']);

            return;
        }

        $user = $this->user();
        $set = 0;

        $ticked = array_values(array_intersect($offer['ids'], $this->sameNoteChecked));
        $this->sameNoteChecked = [];

        DB::transaction(function () use ($user, $offer, $ticked, &$set) {
            foreach ($ticked as $id) {
                $t = $this->find($id);

                // Skip anything changed since the question was asked.
                if ($t === null || $t->categoryId !== null) {
                    continue;
                }

                (new UpsertTransaction)->handle($user, $t->id, [
                    'date' => Day::encode($t->date),
                    'accountId' => $t->accountId,
                    'amountCents' => $t->amountCents,
                    'kind' => $t->kind->value,
                    'categoryId' => $offer['categoryId'],
                    'note' => $t->note,
                    'isSample' => $t->isSample,
                ]);
                $set++;
            }
        });

        $text = $offer['message'].' '.__(':entries more set to :category.', [
            'entries' => Format::plural($set, 'entry', 'entries'),
            'category' => $offer['category'],
        ]);

        if ($stay) {
            $this->dirty = true;
            unset($this->ledger);
            Flux::toast(variant: 'success', text: $text);

            return;
        }

        $this->finish($text);
    }

    /**
     * "Every Monday", "Monthly on the 4th", "Every 4 December": how the entry
     * would repeat, read off its date.
     */
    public function repeatDescription(): string
    {
        try {
            $date = Day::parse($this->date);
        } catch (\Throwable) {
            $date = $this->ledger->today;
        }

        return match (Cadence::tryFrom($this->cadence) ?? Cadence::Monthly) {
            Cadence::Weekly => __('Every :day', ['day' => $date->format('l')]),
            Cadence::Monthly => __('Monthly on the :day', ['day' => $date->format('jS')]),
            Cadence::Yearly => __('Every :date', ['date' => $date->format('j F')]),
        };
    }

    /**
     * The recurring rule for an entry, starting the day after it so this one
     * is not expected again.
     *
     * @param  array<string, mixed>  $entry  The validated entry.
     * @return array<string, mixed>
     */
    private function ruleInput(array $entry): array
    {
        $date = Day::parse((string) $entry['date']);
        $cadence = Cadence::tryFrom($this->cadence) ?? Cadence::Monthly;
        $note = (string) $entry['note'];

        return [
            'name' => $note !== '' ? $note : $this->ledger->categoryName((string) $entry['categoryId']),
            'amountCents' => $entry['amountCents'],
            'accountId' => $entry['accountId'],
            'categoryId' => $entry['categoryId'],
            'cadence' => $cadence->value,
            'anchorDay' => $cadence === Cadence::Weekly ? Day::weekday($date) : Day::day($date),
            'anchorMonth' => Day::month($date),
            'startsOn' => Day::encode(Day::plus($date, 1)),
            'endsOn' => null,
            'paused' => false,
        ];
    }

    /**
     * The entry's comments, oldest first.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, TransactionComment>
     */
    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, TransactionAttachment>
     */
    #[Computed]
    public function attachments(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->transaction()?->attachments()->with('user:id,name')->oldest('id')->get() ?? new \Illuminate\Database\Eloquent\Collection;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, \App\Models\Tag>
     */
    #[Computed]
    public function tags(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->transaction()?->tags()->get() ?? new \Illuminate\Database\Eloquent\Collection;
    }

    /**
     * Every tag in the organization, for suggestions while typing.
     *
     * @return list<string>
     */
    #[Computed]
    public function tagSuggestions(): array
    {
        return $this->user()->organization()->tags()->orderBy('name')->pluck('name')->all();
    }

    public function addTag(): void
    {
        $entry = $this->transaction();

        if ($entry === null) {
            return;
        }

        try {
            (new TagEntry)->add($entry, $this->tag);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['tag' => collect($e->errors())->flatten()->first()]);
        }

        $this->tag = '';
        $this->dirty = true;
        unset($this->tags, $this->tagSuggestions);
    }

    public function removeTag(int $id): void
    {
        $entry = $this->transaction();

        if ($entry !== null) {
            (new TagEntry)->remove($entry, $id);
            $this->dirty = true;
        }

        unset($this->tags, $this->tagSuggestions);
    }

    /** Saves the files just picked on the entry being viewed. */
    public function updatedUploads(): void
    {
        $entry = $this->transaction();
        $files = $this->uploads;
        $this->uploads = [];

        if ($entry === null) {
            return;
        }

        $added = 0;

        foreach ($files as $file) {
            try {
                (new AttachFile)->handle($this->user(), $entry, $file);
                $added++;
            } catch (ValidationException $e) {
                Flux::toast(variant: 'danger', text: $file->getClientOriginalName().': '.(collect($e->errors())->flatten()->first() ?? __('could not be attached.')));
            }
        }

        unset($this->attachments);
        $this->dirty = $this->dirty || $added > 0;

        if ($added > 0) {
            Flux::toast(variant: 'success', text: trans_choice('{1} File attached.|[2,*] :count files attached.', $added, ['count' => $added]));
        }
    }

    public function removeAttachment(int $id): void
    {
        $entry = $this->transaction();
        $entry?->attachments()->whereKey($id)->first()?->discard();
        unset($this->attachments);
        $this->dirty = true;
    }

    #[Computed]
    public function comments(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->transaction()?->comments()->with('user:id,name')->oldest()->oldest('id')->get() ?? new \Illuminate\Database\Eloquent\Collection;
    }

    public function addComment(): void
    {
        $this->comment = trim($this->comment);
        $this->validate(['comment' => ['required', 'string', 'max:'.PostComment::MAX_LENGTH]], [], ['comment' => __('comment')]);

        $transaction = $this->transaction();

        if ($transaction === null) {
            return;
        }

        [, $emailed] = (new PostComment)->handle($this->user(), $transaction, $this->comment);

        if ($emailed !== []) {
            Flux::toast(text: __('Emailed :names.', ['names' => implode(', ', $emailed)]));
        }

        $this->reset('comment');
        unset($this->comments);
        $this->dispatch('ledger-changed');
    }

    /** Marks the entry as needing a look, or as answered. */
    public function toggleNeedsLook(): void
    {
        $transaction = $this->transaction();

        if ($transaction === null) {
            return;
        }

        $transaction->flagForLook($transaction->needs_look_at === null ? $this->user() : null);
        $this->dispatch('ledger-changed');
    }


    public function deleteComment(int $id): void
    {
        TransactionComment::query()->where('user_id', $this->user()->id)->whereKey($id)->delete();

        unset($this->comments);
    }

    /** From the details to the form. */
    public function edit(): void
    {
        if ($this->editingId !== null && $this->transferId === null) {
            $this->viewing = false;
        }
    }

    /** Back from the form to the details, dropping what was typed. */
    public function cancelEdit(): void
    {
        $id = $this->editingId;

        if ($id === null) {
            Flux::modal('entry')->close();

            return;
        }

        $this->open($id);
    }

    public function delete(): void
    {
        $user = $this->user();

        if ($this->transferId !== null) {
            (new DeleteTransfer)->handle($user, $this->transferId);
        } elseif ($this->editingId !== null) {
            (new DeleteTransaction)->handle($user, $this->editingId);
        } else {
            return;
        }

        $this->finish($this->transferId !== null ? __('Both sides of the transfer were deleted.') : __('Entry deleted.'));
    }

    /**
     * @return list<\App\Tallora\Data\Category>
     */
    public function pickableCategories(): array
    {
        $income = $this->kind === 'income';

        return array_values(array_filter($this->ledger->categories(), fn ($c) => $c->isIncome === $income));
    }

    private function finish(string $message): void
    {
        Flux::modal('entry')->close();
        Flux::toast(variant: 'success', text: $message);
        $this->dispatch('ledger-changed');
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }

    /** The stored row behind the entry being shown, if it is one of the user's. */
    private function transaction(): ?Transaction
    {
        if ($this->editingId === null) {
            return null;
        }

        return $this->user()->transactions()->where('client_id', $this->editingId)->first();
    }

    private function find(string $id): ?Txn
    {
        foreach ($this->ledger->txns() as $t) {
            if ($t->id === $id) {
                return $t;
            }
        }

        return null;
    }

    /**
     * What was typed, in cents; null when it is not a positive amount.
     */
    private function cents(): ?int
    {
        $cents = Format::parseCents($this->amount, $this->user()->organization()->currency_symbol);

        return $cents !== null && $cents > 0 ? $cents : null;
    }

    private function decimal(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * The account the last entry came from, or the first live one. Not simply
     * the first: that is the cash wallet, the account most people spend least from.
     */
    private function recentAccount(): ?string
    {
        $live = array_map(fn ($a) => $a->id, $this->ledger->liveAccounts());

        foreach ($this->ledger->txns() as $t) {
            if (in_array($t->accountId, $live, true)) {
                return $t->accountId;
            }
        }

        return $live[0] ?? null;
    }

    /**
     * The category of the most recent budgeted expense, or the first spending category.
     */
    private function recentSpendCategory(): ?string
    {
        $budgeted = array_map(fn ($e) => $e->categoryId, $this->ledger->envelopes());

        foreach ($this->ledger->txns() as $t) {
            if ($t->kind === TransactionKind::Expense && $t->categoryId !== null && in_array($t->categoryId, $budgeted, true)) {
                return $t->categoryId;
            }
        }

        foreach ($this->ledger->categories() as $c) {
            if (! $c->isIncome) {
                return $c->id;
            }
        }

        return null;
    }

    private function otherAccount(): ?string
    {
        foreach ($this->ledger->liveAccounts() as $a) {
            if ($a->id !== $this->accountId) {
                return $a->id;
            }
        }

        return null;
    }

    /**
     * Puts the actions' messages on the fields of this form.
     *
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, array<int, string>>
     */
    private function fieldErrors(array $errors): array
    {
        $fields = ['fromAccountId' => 'accountId', 'amountCents' => 'amount', 'fromTransactionId' => 'amount', 'toTransactionId' => 'amount'];
        $out = [];

        foreach ($errors as $key => $messages) {
            $out[$fields[$key] ?? $key] = $messages;
        }

        return $out;
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = auth()->user()->organization()->currency_symbol;
    $accounts = $ledger->liveAccounts();
    // An entry on an archived account keeps that account on offer while it is edited.
    $current = $ledger->account($accountId);
    if ($current !== null && $current->archived) {
        $accounts[] = $current;
    }
    $categories = $this->pickableCategories();
    $isTransfer = $kind === 'transfer';
    $viewingTransfer = $transferId !== null;
    $zone = auth()->user()->timezone ?: config('app.timezone');
    $people = auth()->user()->organization()->users()->get();
    $mentionable = Mentions::names($people->where('id', '!=', auth()->id()));
    $flagged = $viewing && ! $viewingTransfer ? auth()->user()->transactions()->with('needsLookBy:id,name')->where('client_id', $editingId)->first(['id', 'needs_look_by', 'needs_look_at']) : null;
@endphp

<div>
    <flux:modal name="entry" class="w-full max-w-lg" wire:close="closed" data-test="entry-modal">
        @if ($sameNote)
            @php
                $others = array_values(array_filter(array_map(fn ($id) => $ledger->txn($id), $sameNote['ids'])));
                $count = count($sameNote['ids']);
                $ticked = count(array_intersect($sameNote['ids'], $sameNoteChecked));
            @endphp
            <div class="space-y-5" data-test="same-note">
                <div>
                    <flux:heading size="lg">{{ __('Set the others too?') }}</flux:heading>
                    <flux:text class="mt-2">
                        {{ trans_choice('{1} 1 other uncategorized entry is also noted “:note”. Set it to :category too?|[2,*] :count other uncategorized entries are also noted “:note”. Set them to :category too?', $count, ['note' => $sameNote['note'], 'category' => $sameNote['category'], 'count' => $count]) }}
                    </flux:text>
                </div>

                <flux:card class="max-h-80 divide-y divide-zinc-100 overflow-y-auto py-0 dark:divide-zinc-700">
                    @foreach ($others as $t)
                        {{-- Untick one that isn't really the same shop to leave it as it is. --}}
                        <label class="flex cursor-pointer items-center gap-3" wire:key="same-note-{{ $t->id }}">
                            <input type="checkbox" value="{{ $t->id }}" wire:model.live="sameNoteChecked"
                                class="size-4 rounded border-zinc-300 text-zinc-900 dark:border-zinc-600" data-test="same-note-check">
                            <div class="min-w-0 flex-1">
                                <x-ledger.row
                                    :title="Format::fullDate($t->date)"
                                    :subtitle="$ledger->account($t->accountId)?->name ?? ''"
                                    :cents="$t->amountCents"
                                    :symbol="$symbol"
                                />
                            </div>
                        </label>
                    @endforeach
                </flux:card>

                <div class="flex items-center gap-2">
                    <flux:spacer />
                    <flux:button variant="ghost" wire:click="applySameNote(false)" data-test="same-note-no">{{ __('No, just this one') }}</flux:button>
                    <flux:button variant="primary" wire:click="applySameNote(true)" :disabled="$ticked === 0" data-test="same-note-yes">
                        {{ trans_choice('{0} Set none|{1} Set 1 more|[2,*] Set :count more', $ticked, ['count' => $ticked]) }}
                    </flux:button>
                </div>
            </div>
        @else
        <form wire:submit="save" class="space-y-5">
            <flux:heading size="lg">
                @if ($viewingTransfer)
                    {{ __('Transfer') }}
                @elseif ($viewing)
                    {{ $note !== '' ? $note : ($ledger->category($categoryId)?->name ?? __('Entry')) }}
                @elseif ($editingId)
                    {{ __('Edit entry') }}
                @else
                    {{ __('Add entry') }}
                @endif
            </flux:heading>

            @if ($viewingTransfer)
                {{-- A transfer is entered as a pair and only ever deleted as one. --}}
                <div class="space-y-1 text-sm">
                    <div class="text-2xl font-bold tabular-nums">{{ Format::money((int) round((float) $amount * 100), $symbol) }}</div>
                    <flux:text>
                        {{ __('From :from to :to on :date', [
                            'from' => $ledger->account($accountId)?->name ?? '?',
                            'to' => $ledger->account($toAccountId)?->name ?? '?',
                            'date' => Format::fullDate(Day::parse($date)),
                        ]) }}
                    </flux:text>
                    @if ($note !== '')
                        <flux:text>{{ $note }}</flux:text>
                    @endif
                    <flux:text class="pt-2 text-xs">{{ __('Both sides of a transfer are deleted together, so the two accounts always stay in balance. To change it, delete it and enter it again.') }}</flux:text>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" wire:click="delete" wire:confirm="{{ __('Delete both sides of this transfer?') }}" data-test="entry-delete">
                        {{ __('Delete transfer') }}
                    </flux:button>
                </div>
            @elseif ($viewing)
                @php
                    $cents = (int) round((float) $amount * 100);
                    $rows = [
                        __('Type') => $kind === 'income' ? __('Received') : __('Spent'),
                        __('Date') => Format::fullDate(Day::parse($date)),
                    ];
                @endphp

                <div data-test="entry-details">
                    <div @class(['text-3xl font-bold tabular-nums', 'text-emerald-600 dark:text-emerald-400' => $kind === 'income'])>
                        {{ ($kind === 'income' ? '+' : '−').Format::money($cents, $symbol) }}
                    </div>

                    <dl class="mt-4 divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                        @foreach ($rows as $label => $value)
                            <div class="flex justify-between gap-4 py-2">
                                <dt class="text-zinc-500 dark:text-zinc-400">{{ $label }}</dt>
                                <dd class="text-right font-medium">{{ $value }}</dd>
                            </div>
                        @endforeach
                        {{-- Changed right here, no edit form needed: saved as soon as it is picked. --}}
                        <div class="flex items-center justify-between gap-4 py-1.5">
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Account') }}</dt>
                            <dd class="w-48">
                                <flux:select wire:model.live="accountId" size="sm" data-test="details-account">
                                    @foreach ($accounts as $a)
                                        <flux:select.option :value="$a->id">{{ $a->name }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-4 py-1.5">
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Category') }}</dt>
                            <dd class="w-48">
                                <flux:select wire:model.live="categoryId" size="sm" data-test="details-category">
                                    <flux:select.option value="">{{ __('Uncategorized') }}</flux:select.option>
                                    @foreach ($categories as $category)
                                        <flux:select.option :value="$category->id">{{ $category->name }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            </dd>
                        </div>
                    </dl>
                </div>

                <div class="space-y-2" data-test="entry-tags">
                    <flux:heading size="sm">{{ __('Tags') }}</flux:heading>
                    <div class="flex flex-wrap items-center gap-1.5">
                        @foreach ($this->tags as $t)
                            <span class="inline-flex items-center gap-1 rounded-full bg-zinc-100 py-0.5 pr-1 pl-2.5 text-xs font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200" wire:key="tag-{{ $t->id }}" data-test="entry-tag">
                                {{ $t->name }}
                                <button type="button" wire:click="removeTag({{ $t->id }})" class="rounded-full p-0.5 hover:bg-zinc-200 dark:hover:bg-zinc-700" title="{{ __('Remove tag') }}" data-test="entry-tag-remove">
                                    <flux:icon.x-mark variant="micro" class="size-3" />
                                </button>
                            </span>
                        @endforeach
                        <div class="min-w-32 flex-1">
                            <input type="text" wire:model="tag" wire:keydown.enter.prevent="addTag" list="entry-tag-suggestions" maxlength="{{ \App\Models\Tag::MAX_LENGTH }}"
                                placeholder="{{ $this->tags->isEmpty() ? __('Add a tag, e.g. work or tax') : __('Add another…') }}"
                                class="w-full rounded-md border-0 bg-transparent px-1 py-0.5 text-sm placeholder:text-zinc-400 focus:ring-1 focus:ring-zinc-300 dark:focus:ring-zinc-600"
                                data-test="entry-tag-input">
                            <datalist id="entry-tag-suggestions">
                                @foreach (array_diff($this->tagSuggestions, $this->tags->pluck('name')->all()) as $suggestion)
                                    <option value="{{ $suggestion }}"></option>
                                @endforeach
                            </datalist>
                        </div>
                    </div>
                    @error('tag') <flux:text class="text-xs text-red-600">{{ $message }}</flux:text> @enderror
                </div>

                <div class="space-y-3" data-test="entry-attachments">
                    <div class="flex items-center justify-between">
                        <flux:heading size="sm">{{ __('Photos & documents') }}</flux:heading>
                        <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-md px-2 py-1 text-xs font-medium text-zinc-600 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800">
                            <flux:icon.paper-clip variant="micro" />
                            {{ __('Attach') }}
                            <input type="file" multiple class="sr-only" wire:model="uploads"
                                accept="image/*,.heic,.heif,application/pdf" data-test="entry-attach">
                        </label>
                    </div>

                    <div wire:loading wire:target="uploads" class="text-xs text-zinc-500">{{ __('Uploading…') }}</div>

                    @if ($this->attachments->isNotEmpty())
                        <div class="grid grid-cols-4 gap-2">
                            @foreach ($this->attachments as $file)
                                @php
                                    $fileUrl = route('ledger.attachment', $file->id);
                                    $shown = $file->isImage() && ! in_array($file->mime, ['image/heic', 'image/heif'], true);
                                @endphp
                                <div class="group relative" wire:key="attachment-{{ $file->id }}" data-test="entry-attachment">
                                    <a href="{{ $fileUrl }}" target="_blank" rel="noopener"
                                        class="flex aspect-square items-center justify-center overflow-hidden rounded-lg border border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800"
                                        title="{{ $file->name }} · {{ Format::bytes($file->size) }}">
                                        @if ($shown)
                                            <img src="{{ $fileUrl }}" alt="{{ $file->name }}" loading="lazy" class="size-full object-cover">
                                        @else
                                            <div class="flex flex-col items-center gap-1 px-1 text-center">
                                                <flux:icon.document-text class="size-6 text-zinc-400" />
                                                <span class="line-clamp-2 text-[10px] break-all text-zinc-500">{{ $file->name }}</span>
                                            </div>
                                        @endif
                                    </a>
                                    <button type="button" wire:click="removeAttachment({{ $file->id }})" wire:confirm="{{ __('Remove this file?') }}"
                                        class="absolute top-1 right-1 hidden rounded-full bg-black/60 p-0.5 text-white group-hover:block" title="{{ __('Remove') }}" data-test="entry-attachment-remove">
                                        <flux:icon.x-mark variant="micro" />
                                    </button>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <flux:text class="text-xs">{{ __('Add a receipt, invoice or warranty: photos or PDFs, up to 10 MB each.') }}</flux:text>
                    @endif
                    @error('uploads.*') <flux:text class="text-xs text-red-600">{{ $message }}</flux:text> @enderror
                </div>

                <div class="space-y-3" data-test="entry-comments">
                    @if ($flagged?->needs_look_at)
                        <flux:callout variant="warning" icon="flag" data-test="entry-needs-look">
                            <flux:callout.heading>{{ __('Needs a look') }}</flux:callout.heading>
                            <flux:callout.text>
                                {{ __(':name asked :when. A reply from someone else marks it answered.', [
                                    'name' => $flagged->needs_look_by === auth()->id() ? __('You') : ($flagged->needsLookBy->name ?? __('Someone')),
                                    'when' => $flagged->needs_look_at->diffForHumans(),
                                ]) }}
                            </flux:callout.text>
                            <x-slot name="actions">
                                <flux:button size="sm" wire:click="toggleNeedsLook" data-test="entry-resolve">{{ __('Mark as answered') }}</flux:button>
                            </x-slot>
                        </flux:callout>
                    @endif

                    <div class="flex items-center justify-between">
                        <flux:heading size="sm">{{ __('Comments') }}</flux:heading>
                        @if ($flagged !== null && ! $flagged->needs_look_at)
                            <flux:button size="xs" variant="ghost" icon="flag" wire:click="toggleNeedsLook" data-test="entry-flag">{{ __('Needs a look') }}</flux:button>
                        @endif
                    </div>

                    @if ($this->comments->isNotEmpty())
                        <ul class="max-h-60 space-y-2 overflow-y-auto">
                            @foreach ($this->comments as $c)
                                <li class="rounded-lg bg-zinc-50 px-3 py-2 dark:bg-zinc-800/60" wire:key="comment-{{ $c->id }}" data-test="entry-comment">
                                    <div class="flex items-center justify-between gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                                        <span title="{{ $c->created_at?->setTimezone($zone)->format('j F Y, g:i a') }}">@if ($c->user_id !== auth()->id())<span class="font-medium text-zinc-700 dark:text-zinc-300">{{ $c->user?->name ?? __('Someone') }}</span> · @endif{{ $c->created_at === null || $c->created_at->gt(now()->subMinute()) ? __('Just now') : $c->created_at->diffForHumans() }}</span>
                                        @if ($c->user_id === auth()->id())
                                        <button type="button" class="hover:text-red-600" wire:click="deleteComment({{ $c->id }})" wire:confirm="{{ __('Delete this comment?') }}" data-test="entry-comment-delete">
                                            {{ __('Delete') }}
                                        </button>
                                        @endif
                                    </div>
                                    <p class="mt-1 text-sm whitespace-pre-line break-words">{{ Mentions::highlight($c->body, $people) }}</p>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <div class="flex items-end gap-2">
                        <div class="relative flex-1"
                            x-data="{
                                names: @js($mentionable),
                                open: false, query: '', start: 0, el: null, active: 0,
                                get matches() { const q = this.query.toLowerCase(); return this.names.filter(n => n.toLowerCase().split(' ').some(w => w.startsWith(q)) || n.toLowerCase().startsWith(q)).slice(0, 5) },
                                detect(el) {
                                    this.el = el;
                                    const m = el.value.slice(0, el.selectionStart).match(/(^|\s)@([^\s@]*)$/);
                                    this.open = m !== null && this.names.length > 0;
                                    if (m) { this.query = m[2]; this.start = el.selectionStart - m[2].length - 1; this.active = 0; }
                                },
                                pick(name) {
                                    const el = this.el, end = el.selectionStart;
                                    el.value = el.value.slice(0, this.start) + '@' + name + ' ' + el.value.slice(end);
                                    const pos = this.start + name.length + 2;
                                    el.setSelectionRange(pos, pos);
                                    el.dispatchEvent(new Event('input', { bubbles: true }));
                                    el.focus();
                                    this.open = false;
                                },
                                key(e) {
                                    if (! this.open || this.matches.length === 0) return;
                                    if (e.key === 'ArrowDown') { this.active = (this.active + 1) % this.matches.length; e.preventDefault(); }
                                    else if (e.key === 'ArrowUp') { this.active = (this.active + this.matches.length - 1) % this.matches.length; e.preventDefault(); }
                                    else if ((e.key === 'Enter' && ! e.metaKey && ! e.ctrlKey) || e.key === 'Tab') { this.pick(this.matches[this.active]); e.preventDefault(); }
                                    else if (e.key === 'Escape') { this.open = false; e.stopPropagation(); e.preventDefault(); }
                                },
                            }"
                            x-on:input="detect($event.target)"
                            x-on:keydown="key($event)"
                            x-on:click.outside="open = false">
                            <flux:textarea wire:model="comment" rows="2" resize="none" :placeholder="$mentionable === [] ? __('Add a comment…') : __('Add a comment… type @ to ask someone')" x-on:keydown.meta.enter.prevent="$wire.addComment()" x-on:keydown.ctrl.enter.prevent="$wire.addComment()" data-test="entry-comment-input" />
                            <div x-show="open && matches.length" x-cloak class="absolute bottom-full left-0 z-10 mb-1 w-64 overflow-hidden rounded-lg border border-zinc-200 bg-white shadow-lg dark:border-zinc-700 dark:bg-zinc-800" data-test="mention-picker">
                                <template x-for="(name, i) in matches" :key="name">
                                    <button type="button" class="block w-full px-3 py-2 text-left text-sm" :class="i === active ? 'bg-zinc-100 dark:bg-zinc-700' : ''" x-on:mousedown.prevent="pick(name)" x-text="'@' + name" data-test="mention-option"></button>
                                </template>
                            </div>
                        </div>
                        <flux:button variant="filled" wire:click="addComment" data-test="entry-comment-add">{{ __('Post') }}</flux:button>
                    </div>
                    <flux:error name="comment" />
                    @if ($mentionable !== [])
                        <flux:text class="text-xs">{{ __('Mention someone with @ to ask them: it shows under Needs a look on Today, and they get an email unless they turned those off.') }}</flux:text>
                    @endif
                </div>

                @php
                    $earlier = $this->earlierSameNote();
                @endphp
                @if ($earlier !== [])
                    <section data-test="entry-same-note">
                        <div class="flex items-baseline justify-between">
                            <flux:heading size="sm">{{ __('Earlier “:note”', ['note' => trim($note)]) }}</flux:heading>
                            <span class="text-xs text-zinc-500 dark:text-zinc-400">
                                {{ __(':count, averaging :avg', ['count' => Format::plural(count($earlier), 'entry', 'entries'), 'avg' => Format::money(intdiv(abs(array_sum(array_map(fn ($t) => $t->amountCents, $earlier))), count($earlier)), $symbol)]) }}
                            </span>
                        </div>
                        <div class="mt-1 max-h-56 divide-y divide-zinc-100 overflow-y-auto dark:divide-zinc-800">
                            @foreach ($earlier as $t)
                                <button type="button" class="block w-full text-left" wire:key="same-{{ $t->id }}" wire:click="open(@js($t->id))" data-test="entry-same-note-row">
                                    <x-ledger.row
                                        :title="Format::fullDate($t->date)"
                                        :subtitle="($ledger->account($t->accountId)?->name ?? '—').' · '.$ledger->categoryName($t->categoryId)"
                                        :cents="$t->amountCents"
                                        :symbol="$symbol"
                                        :hue="$ledger->category($t->categoryId)?->hueIndex"
                                    />
                                </button>
                            @endforeach
                        </div>
                    </section>
                @endif

                <div class="flex items-center gap-2">
                    <flux:button variant="ghost" icon="trash" wire:click="delete" wire:confirm="{{ __('Delete this entry?') }}" data-test="entry-delete">
                        {{ __('Delete') }}
                    </flux:button>
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" icon="pencil-square" wire:click="edit" data-test="entry-edit">
                        {{ __('Edit') }}
                    </flux:button>
                </div>
            @else
                <flux:radio.group wire:model.live="kind" variant="segmented" data-test="entry-kind">
                    <flux:radio value="expense" :label="__('Spent')" />
                    <flux:radio value="income" :label="__('Received')" />
                    <flux:radio value="transfer" :label="__('Transfer')" />
                </flux:radio.group>

                @if ($accounts === [] || (! $isTransfer && $categories === []))
                    <flux:callout variant="warning" icon="exclamation-triangle">
                        <flux:callout.text>
                            @if ($accounts === [])
                                {{ __('There are no accounts to enter this against yet.') }}
                                <flux:link :href="route('ledger.accounts')" wire:navigate>{{ __('Add an account first') }}</flux:link>
                            @else
                                {{ __('There are no categories of this kind yet.') }}
                                <flux:link :href="route('ledger.categories')" wire:navigate>{{ __('Add a category first') }}</flux:link>
                            @endif
                        </flux:callout.text>
                    </flux:callout>
                @endif

                <div class="grid grid-cols-2 gap-4">
                    <flux:input wire:model="amount" :label="__('Amount').' ('.$symbol.')'" inputmode="decimal" placeholder="0.00" autofocus data-test="entry-amount" />
                    <flux:input wire:model.live="date" type="date" :label="__('Date')" data-test="entry-date" />
                </div>

                <div @class(['grid gap-4', 'grid-cols-2' => $isTransfer])>
                    <flux:select wire:model="accountId" :label="$isTransfer ? __('From') : __('Account')" data-test="entry-account">
                        <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                        @foreach ($accounts as $account)
                            <flux:select.option :value="$account->id">{{ $account->name }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($isTransfer)
                        <flux:select wire:model="toAccountId" :label="__('To')" data-test="entry-to-account">
                            <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                            @foreach ($accounts as $account)
                                <flux:select.option :value="$account->id">{{ $account->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                </div>

                @unless ($isTransfer)
                    <flux:select wire:model="categoryId" :label="__('Category')" data-test="entry-category">
                        <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                        @foreach ($categories as $category)
                            <flux:select.option :value="$category->id">{{ $category->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endunless

                <flux:input wire:model="note" :label="__('Note')" :placeholder="__('Optional')" data-test="entry-note" />

                @if ($isTransfer && $editingId)
                    <flux:callout icon="arrows-right-left" data-test="entry-convert-note">
                        <flux:callout.text>{{ __('Saving turns this entry into one side of a transfer and adds the other side to the second account. It stops counting as spending or income, and loses its category.') }}</flux:callout.text>
                    </flux:callout>
                @endif

                @unless ($isTransfer)
                    <div class="space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                        <flux:switch wire:model.live="repeats" :label="__('Repeats')" :description="__('Rent, a subscription, your pay: Kippan expects it again and sets the money aside. You still enter or import each one when it happens.')" data-test="entry-repeats" />

                        @if ($repeats)
                            <flux:radio.group wire:model.live="cadence" variant="segmented" size="sm" data-test="entry-cadence">
                                <flux:radio value="weekly" :label="__('Weekly')" />
                                <flux:radio value="monthly" :label="__('Monthly')" />
                                <flux:radio value="yearly" :label="__('Yearly')" />
                            </flux:radio.group>
                            <flux:text class="text-sm" data-test="entry-repeat-summary">
                                {{ $this->repeatDescription() }}, {{ __('from the date above.') }}
                                {{ __('Change or stop it any time on') }} <flux:link :href="route('ledger.bills')" wire:navigate>{{ __('Recurring') }}</flux:link>.
                            </flux:text>
                        @endif
                    </div>
                @endunless

                <div class="flex items-center gap-2">
                    @if ($editingId)
                        <flux:button variant="ghost" icon="trash" wire:click="delete" wire:confirm="{{ __('Delete this entry?') }}" data-test="entry-delete">
                            {{ __('Delete') }}
                        </flux:button>
                    @endif
                    <flux:spacer />
                    @if ($editingId)
                        <flux:button variant="ghost" wire:click="cancelEdit" data-test="entry-cancel">{{ __('Cancel') }}</flux:button>
                    @else
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                    @endif
                    <flux:button type="submit" variant="primary" data-test="entry-save">
                        {{ $editingId ? __('Save') : __('Add') }}
                    </flux:button>
                </div>
            @endif
        </form>
        @endif
    </flux:modal>
</div>
