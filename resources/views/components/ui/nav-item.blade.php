@props([
    'href' => '#',
    'icon' => null,
    'active' => false,
    'badge' => null,
    'disabled' => false,
    'sub' => false,
])

@php
    $classes = $sub
        ? 'group flex min-h-8 items-center gap-2 px-2.5 py-1.5 rounded-lg text-xs transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-300 '
        : 'group flex min-h-11 items-center gap-3 px-3 py-2 rounded-xl text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-300 ';

    $state = match (true) {
        $disabled => 'text-neutral-400 dark:text-neutral-600 cursor-not-allowed',
        (bool) $active => $sub
            ? 'bg-emerald-50 text-emerald-800 font-semibold ring-1 ring-inset ring-emerald-100 dark:bg-emerald-400/15 dark:text-emerald-100 dark:ring-emerald-300/15'
            : 'bg-emerald-100/70 text-emerald-900 font-semibold ring-1 ring-inset ring-emerald-200/80 dark:bg-emerald-400/20 dark:text-white dark:shadow-lg dark:ring-emerald-300/20',
        default => 'text-neutral-700 font-medium hover:bg-emerald-50 hover:text-emerald-800 dark:text-emerald-50/80 dark:hover:bg-white/10 dark:hover:text-white',
    };
@endphp

<a
    href="{{ $disabled ? '#' : $href }}"
    @if ($disabled) aria-disabled="true" tabindex="-1" @endif
    @if ($active) aria-current="page" @endif
    {{ $attributes->merge(['class' => $classes.' '.$state]) }}
>
    @if ($icon)
        <x-ui.icon
            :name="$icon"
            class="{{ $sub ? 'w-4 h-4' : 'w-[19px] h-[19px]' }} shrink-0 {{ $active ? 'text-emerald-700 dark:text-emerald-300' : 'text-neutral-500 group-hover:text-emerald-700 dark:text-emerald-100/65 dark:group-hover:text-emerald-200' }}"
        />
    @elseif ($sub)
        <span class="w-1.5 h-1.5 rounded-full shrink-0 transition-colors {{ $active ? 'bg-emerald-700 ring-2 ring-emerald-700/20 dark:bg-emerald-300 dark:ring-emerald-300/25' : 'bg-neutral-400 group-hover:bg-emerald-600 dark:bg-emerald-100/35 dark:group-hover:bg-emerald-200/70' }}"></span>
    @endif

    <span class="flex-1 truncate">{{ $slot }}</span>

    @if ($disabled)
        <span class="text-[10px] font-medium uppercase tracking-wide text-neutral-400 dark:text-emerald-100/40">Soon</span>
    @elseif ($badge)
        <span class="px-1.5 py-0.5 rounded-full text-[10px] font-semibold tabular-nums
                     {{ $active ? 'bg-emerald-200 text-emerald-900 dark:bg-emerald-300/20 dark:text-emerald-100' : 'bg-emerald-50 text-emerald-700 dark:bg-white/10 dark:text-emerald-100/75' }}">
            {{ $badge }}
        </span>
    @endif
</a>
