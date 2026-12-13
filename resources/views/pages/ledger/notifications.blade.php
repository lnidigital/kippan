<?php

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Notifications')] class extends Component {
    private const PAGE = 50;

    public int $limit = self::PAGE;

    /** @var list<string> Unread when the page opened, so they stay marked "New" while it is open. */
    public array $fresh = [];

    public function mount(): void
    {
        // Opening the page counts as seeing them: the red dot goes.
        $unread = Auth::user()->unreadNotifications();
        $this->fresh = $unread->pluck('id')->all();
        $unread->update(['read_at' => now()]);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, DatabaseNotification> */
    #[Computed]
    public function notifications(): \Illuminate\Database\Eloquent\Collection
    {
        return Auth::user()->notifications()->latest()->limit($this->limit + 1)->get();
    }

    public function more(): void
    {
        $this->limit += self::PAGE;
        unset($this->notifications);
    }

    public function remove(string $id): void
    {
        Auth::user()->notifications()->whereKey($id)->delete();
        unset($this->notifications);
    }

    public function clearAll(): void
    {
        Auth::user()->notifications()->delete();
        unset($this->notifications);
    }
}; ?>

@php
    $all = $this->notifications;
    $hasMore = $all->count() > $limit;
    $zone = auth()->user()->timezone ?: config('app.timezone');
@endphp

<div class="mx-auto flex w-full max-w-3xl flex-col gap-6" data-test="notifications-page">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">{{ __('Notifications') }}</flux:heading>
        @if ($all->isNotEmpty())
            <flux:button size="sm" variant="ghost" icon="trash" wire:click="clearAll" wire:confirm="{{ __('Remove every notification?') }}" data-test="notifications-clear">{{ __('Clear all') }}</flux:button>
        @endif
    </div>

    @if ($all->isEmpty())
        <flux:card data-test="notifications-empty">
            <flux:heading>{{ __('Nothing yet') }}</flux:heading>
            <flux:text class="mt-1">{{ __('When someone mentions you with @ on an entry or a card perk, it shows up here.') }}</flux:text>
        </flux:card>
    @else
        <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
            @php
                $authors = \App\Models\User::query()->whereIn('id', $all->take($limit)->pluck('data.author_id')->filter()->unique()->values())->get()->keyBy('id');
            @endphp
            @foreach ($all->take($limit) as $n)
                @php
                    $d = $n->data;
                    $isNew = in_array($n->id, $fresh, true);
                    $author = isset($d['author_id']) ? $authors->get($d['author_id']) : null;
                @endphp
                <div class="group flex items-start gap-3 py-3" wire:key="n-{{ $n->id }}" data-test="notification">
                    <span class="mt-2 size-2 shrink-0 rounded-full {{ $isNew ? 'bg-red-500' : 'bg-transparent' }}" @if ($isNew) data-test="notification-new" @endif></span>
                    <flux:avatar size="sm" circle class="shrink-0" :name="$d['author'] ?? '?'" :initials="$author?->initials() ?? mb_strtoupper(mb_substr($d['author'] ?? '?', 0, 1))" :src="$author?->avatarUrl()" />
                    <a href="{{ $d['url'] ?? '#' }}" class="min-w-0 flex-1">
                        <div class="text-sm">
                            <span class="font-medium">{{ $d['author'] ?? __('Someone') }}</span>
                            {{ match ($d['kind'] ?? '') {
                                'perk-mention' => __('mentioned you on a card perk'),
                                'bill-mention' => __('mentioned you on a recurring payment'),
                                'entry-comment' => __('commented on your entry'),
                                'bill-comment' => __('commented on your recurring payment'),
                                'perk-comment' => __('commented on your card perk'),
                                default => __('mentioned you on an entry'),
                            } }}
                            <span class="text-zinc-500 dark:text-zinc-400">· {{ $d['title'] ?? '' }}</span>
                        </div>
                        @if (! empty($d['body']))
                            <p class="mt-1 line-clamp-3 text-sm text-zinc-600 dark:text-zinc-300">“{{ $d['body'] }}”</p>
                        @endif
                        <div class="mt-1 text-xs text-zinc-400" title="{{ $n->created_at?->setTimezone($zone)->format('j F Y, g:i a') }}">
                            {{ $n->created_at?->diffForHumans() }}@if (! empty($d['organization'])) · {{ $d['organization'] }}@endif
                        </div>
                    </a>
                    <button type="button" class="shrink-0 text-xs text-zinc-400 opacity-0 hover:text-red-600 group-hover:opacity-100" wire:click="remove(@js($n->id))" title="{{ __('Remove') }}" data-test="notification-remove">
                        <flux:icon.x-mark class="size-4" />
                    </button>
                </div>
            @endforeach
        </flux:card>
        @if ($hasMore)
            <flux:button variant="ghost" wire:click="more">{{ __('Show more') }}</flux:button>
        @endif
    @endif
</div>
