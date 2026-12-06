@props([
    'title',
    'subtitle' => null,
    'cents',
    'symbol' => '$',
    'signed' => true,
    // A transfer, a balance or a total: money that is not itself going in or out.
    'neutral' => false,
    'hue' => null,
    'icon' => null,
])

@php
    $color = $neutral ? 'text-zinc-800 dark:text-zinc-100' : ($cents < 0 ? 'text-[#B0483B] dark:text-[#E08A7C]' : 'text-[#2E8C7A] dark:text-[#6FC7B2]');
@endphp

<div {{ $attributes->class('flex items-center gap-3 py-3') }}>
    @if ($icon)
        <flux:icon :name="$icon" variant="outline" class="size-4 shrink-0 text-zinc-400" />
    @else
        <span class="size-2.5 shrink-0 rounded-full" style="background: {{ \App\Tallora\Format::hue($hue) }}"></span>
    @endif

    <div class="min-w-0 flex-1">
        <div class="truncate text-sm font-medium text-zinc-800 dark:text-zinc-100">{{ $title }}</div>
        @if ($subtitle)
            <div class="truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $subtitle }}</div>
        @endif
    </div>

    <div class="shrink-0 text-sm font-semibold tabular-nums {{ $color }}">
        {{ \App\Tallora\Format::money($cents, $symbol, $signed) }}
    </div>
</div>
