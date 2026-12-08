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
    // Small markers after the title: list of [icon, label].
    'marks' => [],
    // Tag names, shown as small chips after the title.
    'tags' => [],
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
        <div class="flex min-w-0 items-center gap-1.5">
            <span class="truncate text-sm font-medium text-zinc-800 dark:text-zinc-100">{{ $title }}</span>
            @foreach ($marks as [$markIcon, $markLabel])
                <span title="{{ $markLabel }}" aria-label="{{ $markLabel }}" data-test="row-mark-{{ $markIcon }}">
                    <flux:icon :name="$markIcon" variant="micro" @class(['size-3.5 shrink-0', 'text-amber-500' => $markIcon === 'flag', 'text-zinc-400' => $markIcon === 'paper-clip', 'text-sky-500' => ! in_array($markIcon, ['flag', 'paper-clip'], true)]) />
                </span>
            @endforeach
            @foreach ($tags as $tagName)
                <span class="shrink-0 rounded-full bg-zinc-100 px-1.5 py-px text-[11px] leading-4 font-medium text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300" data-test="row-tag">{{ $tagName }}</span>
            @endforeach
        </div>
        @if ($subtitle)
            <div class="truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $subtitle }}</div>
        @endif
    </div>

    <div class="shrink-0 text-sm font-semibold tabular-nums {{ $color }}">
        {{ \App\Tallora\Format::money($cents, $symbol, $signed) }}
    </div>
</div>
