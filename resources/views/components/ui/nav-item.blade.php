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
        ? 'group flex min-h-8 items-center gap-2 px-2.5 py-1.5 rounded-lg text-xs transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-600 dark:focus-visible:ring-primary-400 '
        : 'group flex min-h-11 items-center gap-3 px-3 py-2 rounded-xl text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-600 dark:focus-visible:ring-primary-400 ';

    $state = match (true) {
        $disabled => 'text-neutral-400 dark:text-neutral-600 cursor-not-allowed',
        (bool) $active => $sub
            ? 'bg-primary-50 text-primary-600 font-semibold ring-1 ring-inset ring-primary-200/80 dark:bg-primary-900 dark:text-primary-400 dark:ring-primary-500/25'
            : 'bg-primary-50 text-primary-600 font-semibold ring-1 ring-inset ring-primary-200/80 dark:bg-primary-900 dark:text-primary-400 dark:ring-primary-500/25',
        default => 'text-neutral-600 font-medium hover:bg-primary-50 hover:text-primary-600 dark:text-neutral-300 dark:hover:bg-primary-900 dark:hover:text-neutral-100',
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
            class="{{ $sub ? 'w-4 h-4' : 'w-[19px] h-[19px]' }} shrink-0 {{ $active ? 'text-primary-600 dark:text-primary-400' : 'text-neutral-500 group-hover:text-primary-600 dark:text-neutral-400 dark:group-hover:text-primary-400' }}"
        />
    @elseif ($sub)
        <span class="w-1.5 h-1.5 rounded-full shrink-0 transition-colors {{ $active ? 'bg-primary-600 ring-2 ring-primary-600/20 dark:bg-primary-400 dark:ring-primary-400/25' : 'bg-neutral-400 group-hover:bg-primary-600 dark:bg-neutral-500 dark:group-hover:bg-primary-400' }}"></span>
    @endif

    <span class="flex-1 truncate">{{ $slot }}</span>

    @if ($disabled)
        <span class="text-[10px] font-medium uppercase tracking-wide text-neutral-400 dark:text-neutral-500">Soon</span>
    @elseif ($badge)
        <span class="px-1.5 py-0.5 rounded-full text-[10px] font-semibold tabular-nums
                     {{ $active ? 'bg-primary-100 text-primary-700 dark:bg-primary-500/25 dark:text-primary-300' : 'bg-primary-50 text-primary-600 dark:bg-primary-900 dark:text-primary-400' }}">
            {{ $badge }}
        </span>
    @endif
</a>
