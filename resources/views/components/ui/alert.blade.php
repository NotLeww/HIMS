@props([
    'variant' => 'info',
    'title' => null,
    'message' => null,
    'dismissible' => false,
])

@php
    $styles = [
        'info' => ['bg-primary-50 dark:bg-primary-900 border-primary-200 dark:border-neutral-700 text-neutral-900 dark:text-neutral-100', 'text-primary-600 dark:text-primary-400', 'exclamation-triangle'],
        'success' => ['bg-success-50 dark:bg-success-800 border-success-200 dark:border-neutral-700 text-success-700 dark:text-success-300', 'text-success-600 dark:text-success-400', 'clipboard-document-list'],
        'warning' => ['bg-warning-50 dark:bg-warning-900 border-warning-200 dark:border-warning-800/60 text-warning-700 dark:text-warning-300', 'text-warning-600 dark:text-warning-400', 'exclamation-triangle'],
        'danger' => ['bg-danger-50 dark:bg-danger-900 border-danger-200 dark:border-danger-800/60 text-danger-700 dark:text-danger-300', 'text-danger-600 dark:text-danger-300', 'exclamation-triangle'],
    ];
    [$box, $iconTone, $icon] = $styles[$variant] ?? $styles['info'];
@endphp

<div
    @if ($dismissible) x-data="{ show: true }" x-show="show" @endif
    role="{{ in_array($variant, ['danger', 'warning']) ? 'alert' : 'status' }}"
    {{ $attributes->merge(['class' => 'flex items-start gap-3 p-4 border rounded-md text-sm '.$box]) }}
>
    <x-ui.icon :name="$icon" class="w-5 h-5 shrink-0 {{ $iconTone }}" />

    <div class="flex-1 min-w-0">
        @if ($title)
            <p class="font-semibold">{{ $title }}</p>
        @endif
        <div class="{{ $title ? 'mt-0.5' : '' }}">{{ trim($slot) !== '' ? $slot : $message }}</div>
    </div>

    @if ($dismissible)
        <button type="button" x-on:click="show = false"
                class="p-0.5 -m-0.5 rounded opacity-60 hover:opacity-100
                       focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-current">
            <span class="sr-only">Dismiss</span>
            <x-ui.icon name="x-mark" class="w-4 h-4" />
        </button>
    @endif
</div>
