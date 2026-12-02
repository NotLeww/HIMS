@props([
    'address' => null,
    'supplierName' => 'Supplier Pickup Point',
    'heightClass' => 'h-56',
    'addressExpr' => null,
    'supplierNameExpr' => null,
    'compact' => false,
])

<div
    x-data="himsPickupRouteMap({
        address: @js($address ?? ''),
        supplierName: @js($supplierName ?? 'Supplier Pickup Point'),
    })"
    @if ($addressExpr)
        x-effect="updateRoute({{ $addressExpr }}, {{ $supplierNameExpr ?: "'Supplier Pickup Point'" }})"
    @endif
    {{ $attributes->merge(['class' => 'overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-2xs dark:border-neutral-800 dark:bg-neutral-900']) }}
>
    {{-- Map Viewport --}}
    <div class="relative {{ $heightClass }} w-full bg-neutral-100 dark:bg-neutral-800">
        <div x-ref="mapCanvas" class="h-full w-full z-0"></div>

        {{-- Floating Booking-Style Route Header Pill --}}
        <div class="pointer-events-none absolute left-3 top-3 z-[400] flex flex-wrap items-center gap-1.5">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-white/95 px-2.5 py-1 text-[11px] font-semibold text-neutral-800 shadow-sm ring-1 ring-neutral-900/10 backdrop-blur dark:bg-neutral-900/95 dark:text-neutral-100 dark:ring-white/10">
                <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                <span>Logistics 2 Pickup Route</span>
            </span>
        </div>

        {{-- Floating Distance & ETA Pill --}}
        <div x-show="distanceText" x-cloak class="pointer-events-none absolute right-3 top-3 z-[400]">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-neutral-900/90 px-2.5 py-1 text-[11px] font-semibold text-white shadow-sm backdrop-blur dark:bg-emerald-600/95">
                <x-ui.icon name="truck" class="h-3.5 w-3.5 shrink-0" />
                <span class="tabular-nums" x-text="`${distanceText} · ${etaText}`"></span>
            </span>
        </div>

        {{-- Loading Indicator --}}
        <div x-show="loading" x-cloak class="absolute inset-0 z-[450] flex items-center justify-center bg-white/70 backdrop-blur-[1px] dark:bg-neutral-900/70">
            <span class="inline-flex items-center gap-2 rounded-full bg-white px-3 py-1.5 text-xs font-medium text-neutral-700 shadow-sm ring-1 ring-neutral-200 dark:bg-neutral-800 dark:text-neutral-200 dark:ring-neutral-700">
                <svg class="h-3.5 w-3.5 animate-spin text-emerald-600" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                <span>Locating pickup route...</span>
            </span>
        </div>
    </div>

    {{-- MoveIt / Angkas-Style Pickup -> Drop-off Card --}}
    <div class="{{ $compact ? 'p-3' : 'p-3.5' }} space-y-2.5 border-t border-neutral-200 dark:border-neutral-800">
        <div class="relative flex flex-col gap-2.5 pl-6">
            {{-- Vertical dashed route connector --}}
            <span aria-hidden="true" class="absolute bottom-3 left-[7px] top-3 w-px border-l-2 border-dashed border-neutral-300 dark:border-neutral-700"></span>

            {{-- Pickup Point (Supplier) --}}
            <div class="relative min-w-0">
                <span aria-hidden="true" class="absolute -left-6 top-1 flex h-4 w-4 items-center justify-center rounded-full bg-emerald-100 dark:bg-emerald-950/80">
                    <span class="h-2 w-2 rounded-full bg-emerald-600 dark:bg-emerald-400"></span>
                </span>
                <p class="text-[10px] font-semibold uppercase tracking-wider text-emerald-700 dark:text-emerald-400">
                    Pickup Point · <span x-text="supplierName"></span>
                </p>
                <p class="mt-0.5 break-words text-xs font-medium text-neutral-900 dark:text-neutral-100" x-text="address || 'No supplier pickup address recorded'"></p>
            </div>

            {{-- Drop-off Point (Hospital Receiving Dock) --}}
            <div class="relative min-w-0">
                <span aria-hidden="true" class="absolute -left-6 top-1 flex h-4 w-4 items-center justify-center rounded-full bg-primary-100 dark:bg-primary-950/80">
                    <span class="h-2 w-2 rounded-full bg-primary-600 dark:bg-primary-400"></span>
                </span>
                <p class="text-[10px] font-semibold uppercase tracking-wider text-primary-700 dark:text-primary-400">
                    Drop-off Point · Hospital Receiving Dock
                </p>
                <p class="mt-0.5 text-xs font-medium text-neutral-900 dark:text-neutral-100" x-text="`${destinationName} (${destinationAddress})`"></p>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-neutral-100 pt-2 text-[11px] dark:border-neutral-800">
            <span class="text-neutral-500 dark:text-neutral-400" x-text="statusMessage || (resolved ? 'Road route estimated via OpenStreetMap / OSRM.' : 'Select a supplier with a recorded address to preview route.')"></span>
            <a
                x-show="address"
                x-bind:href="googleMapsUrl()"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex items-center gap-1 font-semibold text-primary-700 hover:text-primary-800 hover:underline dark:text-primary-400 dark:hover:text-primary-300"
            >
                <span>Open in Maps</span>
                <x-ui.icon name="arrow-top-right-on-square" class="h-3.5 w-3.5 shrink-0" />
            </a>
        </div>
    </div>
</div>
