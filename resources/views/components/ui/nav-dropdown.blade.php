@props([
    'id' => null,
    'title',
    'icon' => null,
    'active' => false,
    'badge' => null,
])

@php
    $dropdownId = $id ?? \Illuminate\Support\Str::slug($title);
@endphp

<div
    x-data="typeof activeDropdown !== 'undefined' ? {} : { activeDropdown: {{ $active ? "'{$dropdownId}'" : 'null' }} }"
    @keydown.escape.stop="if (activeDropdown === '{{ $dropdownId }}') { activeDropdown = null; $nextTick(() => $refs.trigger.focus()) }"
    class="space-y-1"
>
    <button
        x-ref="trigger"
        type="button"
        @click="activeDropdown = (activeDropdown === '{{ $dropdownId }}' ? null : '{{ $dropdownId }}')"
        class="w-full group flex min-h-11 items-center justify-between rounded-xl px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-600 dark:focus-visible:ring-primary-400 {{ $active ? 'bg-primary-50 text-primary-600 ring-1 ring-inset ring-primary-200/80 dark:bg-primary-900 dark:text-primary-400 dark:ring-primary-500/25' : 'text-neutral-600 hover:bg-primary-50 hover:text-primary-600 dark:text-neutral-300 dark:hover:bg-primary-900 dark:hover:text-neutral-100' }}"
        :aria-expanded="activeDropdown === '{{ $dropdownId }}' ? 'true' : 'false'"
        aria-controls="nav-dropdown-{{ $dropdownId }}"
    >
        <span class="flex items-center gap-2.5 truncate">
            @if ($icon)
                <x-ui.icon
                    :name="$icon"
                    class="w-[19px] h-[19px] shrink-0 {{ $active ? 'text-primary-600 dark:text-primary-400' : 'text-neutral-500 group-hover:text-primary-600 dark:text-neutral-400 dark:group-hover:text-primary-400' }}"
                />
            @endif
            <span class="truncate">{{ $title }}</span>
        </span>

        <span class="flex items-center gap-1.5 shrink-0">
            @if ($badge)
                <span class="px-1.5 py-0.5 rounded-full text-[10px] font-bold tabular-nums {{ $active ? 'bg-primary-100 text-primary-700 dark:bg-primary-500/25 dark:text-primary-300' : 'bg-primary-50 text-primary-600 dark:bg-primary-900 dark:text-primary-400' }}">
                    {{ $badge }}
                </span>
            @endif
            <svg
                class="w-3.5 h-3.5 text-neutral-500 group-hover:text-primary-600 dark:text-neutral-400 dark:group-hover:text-primary-400 transition-transform duration-300 ease-in-out"
                :class="activeDropdown === '{{ $dropdownId }}' ? 'rotate-180 text-primary-600 dark:text-primary-400' : ''"
                fill="none" stroke="currentColor" viewBox="0 0 24 24"
                aria-hidden="true"
            >
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
            </svg>
        </span>
    </button>

    <div
        id="nav-dropdown-{{ $dropdownId }}"
        class="grid transition-[grid-template-rows,opacity] duration-300 ease-in-out overflow-hidden"
        :class="activeDropdown === '{{ $dropdownId }}' ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0 pointer-events-none'"
        :aria-hidden="activeDropdown === '{{ $dropdownId }}' ? 'false' : 'true'"
        :inert="activeDropdown !== '{{ $dropdownId }}'"
    >
        <div class="overflow-hidden min-h-0">
            <div
                class="ml-4 space-y-0.5 border-l border-neutral-200 dark:border-neutral-700 py-1 pl-3 pr-1 transition-transform duration-300 ease-in-out"
                :class="activeDropdown === '{{ $dropdownId }}' ? 'translate-y-0' : '-translate-y-1.5'"
            >
                {{ $slot }}
            </div>
        </div>
    </div>
</div>
