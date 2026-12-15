@props(['c', 'people', 'zone', 'test', 'editing' => false])

{{-- One comment in a details window: who and when, then the text, or the edit box for your own. --}}
@php
    $mine = $c->user_id === auth()->id();
    $editing = $mine && $editing;
    $edited = $c->updated_at !== null && $c->created_at !== null && $c->updated_at->gt($c->created_at->copy()->addSeconds(5));
@endphp
<li class="rounded-lg bg-zinc-50 px-3 py-2 dark:bg-zinc-800/60" wire:key="{{ $test }}-comment-{{ $c->id }}" data-test="{{ $test }}-comment">
    <div class="flex items-center justify-between gap-2 text-xs text-zinc-500 dark:text-zinc-400">
        <span title="{{ $c->created_at?->setTimezone($zone)->format('j F Y, g:i a') }}">@unless ($mine)<span class="inline-flex items-center gap-1 align-middle"><flux:avatar size="xs" circle :name="$c->user?->name ?? '?'" :initials="$c->user?->initials() ?? '?'" :src="$c->user?->avatarUrl()" /><span class="font-medium text-zinc-700 dark:text-zinc-300">{{ $c->user?->name ?? __('Someone') }}</span></span> · @endunless{{ $c->created_at === null || $c->created_at->gt(now()->subMinute()) ? __('Just now') : $c->created_at->diffForHumans() }}@if ($edited)<span title="{{ $c->updated_at->setTimezone($zone)->format('j F Y, g:i a') }}"> · {{ __('edited') }}</span>@endif</span>
        @if ($mine && ! $editing)
            <span class="flex items-center gap-3">
                <button type="button" class="hover:text-zinc-800 dark:hover:text-zinc-200" wire:click="startEditComment({{ $c->id }})" data-test="{{ $test }}-comment-edit">{{ __('Edit') }}</button>
                <button type="button" class="hover:text-red-600" wire:click="deleteComment({{ $c->id }})" wire:confirm="{{ __('Delete this comment?') }}" data-test="{{ $test }}-comment-delete">{{ __('Delete') }}</button>
            </span>
        @endif
    </div>
    @if ($editing)
        <div class="mt-2 space-y-2">
            <flux:textarea wire:model="editingCommentBody" rows="3" resize="vertical" autofocus x-on:keydown.escape.stop="$wire.cancelEditComment()" x-on:keydown.meta.enter="$wire.saveEditComment()" data-test="{{ $test }}-comment-edit-body" />
            <flux:error name="editingCommentBody" />
            <div class="flex justify-end gap-2">
                <flux:button size="xs" variant="ghost" wire:click="cancelEditComment">{{ __('Cancel') }}</flux:button>
                <flux:button size="xs" variant="primary" wire:click="saveEditComment" data-test="{{ $test }}-comment-save">{{ __('Save') }}</flux:button>
            </div>
        </div>
    @else
        <p class="mt-1 text-sm whitespace-pre-line break-words">{{ \App\Tallora\Mentions::highlight($c->body, $people) }}</p>
    @endif
</li>
