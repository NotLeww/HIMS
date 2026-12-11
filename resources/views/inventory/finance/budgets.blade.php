<x-app-layout full-width>
    <x-slot:title>Cost-Center Budgets &amp; Encumbrances</x-slot:title>

    <div class="space-y-4">
        <x-ui.page-header
            title="Cost-Center Budgets &amp; Encumbrances"
            subtitle="Manage fiscal-year budget allocations, soft/hard purchase commitments, and available departmental funds."
            :breadcrumbs="[
                'Home' => route(\App\Support\AuthenticationContext::dashboardRoute()),
                'Procurement & Sourcing' => route('inventory.purchases'),
                'Cost-Center Budgets' => null,
            ]"
        >
            <x-slot:actions>
                <x-ui.button variant="secondary" size="sm" icon="arrow-left" :href="route('inventory.purchases')">
                    Procurement Hub
                </x-ui.button>
                <x-ui.button variant="secondary" size="sm" icon="document-text" :href="route('inventory.finance.invoices')">
                    Supplier Invoices
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        {{-- Fiscal Year Switcher & Unconfigured Alert --}}
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-neutral-200/90 bg-white px-4 py-3 shadow-xs dark:border-neutral-800 dark:bg-neutral-900">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-bold uppercase tracking-wider text-neutral-500 dark:text-neutral-400">Fiscal Year:</span>
                @foreach ($availableYears as $year)
                    <a href="{{ route('inventory.finance.budgets', ['fiscal_year' => $year]) }}"
                       class="inline-flex items-center rounded-lg px-3 py-1.5 text-xs font-semibold transition {{ $fiscalYear === $year ? 'bg-neutral-900 text-white shadow-2xs dark:bg-primary-600' : 'border border-neutral-200 bg-white text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200 dark:hover:bg-neutral-700' }}">
                        FY {{ $year }}
                    </a>
                @endforeach
            </div>
            @if ($summary['unconfigured_count'] > 0)
                <span class="inline-flex items-center gap-1.5 rounded-lg bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-800 ring-1 ring-inset ring-amber-600/20 dark:bg-amber-950/60 dark:text-amber-300 dark:ring-amber-800/60">
                    <x-ui.icon name="exclamation-triangle" class="h-3.5 w-3.5" />
                    {{ $summary['unconfigured_count'] }} {{ str('cost center')->plural($summary['unconfigured_count']) }} missing FY {{ $fiscalYear }} allocation
                </span>
            @endif
        </div>

        {{-- KPI Summary Row --}}
        <div class="grid grid-cols-1 gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
            <div class="flex flex-col justify-between rounded-xl border border-neutral-200/90 bg-white p-5 shadow-xs dark:border-neutral-800 dark:bg-neutral-900/95">
                <p class="text-xs font-bold uppercase tracking-wider text-primary-700 dark:text-primary-300">FY {{ $fiscalYear }} Allocated</p>
                <p class="mt-3 truncate text-2xl font-black tracking-tight tabular-nums text-neutral-950 sm:text-3xl dark:text-white">&#8369;{{ number_format($summary['allocated'], 2) }}</p>
                <p class="mt-3 border-t border-neutral-100 pt-2.5 text-xs text-neutral-500 dark:border-neutral-800 dark:text-neutral-400">Approved annual budget ceiling</p>
            </div>
            <div class="flex flex-col justify-between rounded-xl border border-neutral-200/90 bg-white p-5 shadow-xs dark:border-neutral-800 dark:bg-neutral-900/95">
                <p class="text-xs font-bold uppercase tracking-wider text-amber-700 dark:text-amber-300">Encumbered (PR + PO)</p>
                <p class="mt-3 truncate text-2xl font-black tracking-tight tabular-nums text-amber-600 sm:text-3xl dark:text-amber-400">&#8369;{{ number_format($summary['encumbered'], 2) }}</p>
                <p class="mt-3 border-t border-neutral-100 pt-2.5 text-xs text-neutral-500 dark:border-neutral-800 dark:text-neutral-400">Soft &amp; hard commitments in flight</p>
            </div>
            <div class="flex flex-col justify-between rounded-xl border border-neutral-200/90 bg-white p-5 shadow-xs dark:border-neutral-800 dark:bg-neutral-900/95">
                <p class="text-xs font-bold uppercase tracking-wider text-indigo-700 dark:text-indigo-300">Fulfilled / Spent</p>
                <p class="mt-3 truncate text-2xl font-black tracking-tight tabular-nums text-indigo-600 sm:text-3xl dark:text-indigo-400">&#8369;{{ number_format($summary['spent'], 2) }}</p>
                <p class="mt-3 border-t border-neutral-100 pt-2.5 text-xs text-neutral-500 dark:border-neutral-800 dark:text-neutral-400">Received goods posted against budget</p>
            </div>
            <div class="flex flex-col justify-between rounded-xl border border-neutral-200/90 bg-white p-5 shadow-xs dark:border-neutral-800 dark:bg-neutral-900/95">
                <p class="text-xs font-bold uppercase tracking-wider text-emerald-700 dark:text-emerald-300">Available Uncommitted</p>
                <p class="mt-3 truncate text-2xl font-black tracking-tight tabular-nums text-emerald-600 sm:text-3xl dark:text-emerald-400">&#8369;{{ number_format($summary['available'], 2) }}</p>
                <p class="mt-3 border-t border-neutral-100 pt-2.5 text-xs text-neutral-500 dark:border-neutral-800 dark:text-neutral-400">Remaining headroom for new PRs</p>
            </div>
        </div>

        @if ($errors->any())
            <x-ui.alert variant="danger" title="Budget update failed" :message="$errors->first()" />
        @endif

        {{-- Cost Center Budgets Table --}}
        <x-ui.card :padding="false" title="Departmental Cost-Center Allocations (FY {{ $fiscalYear }})" subtitle="Allocations cannot be reduced below already encumbered and spent balances.">
            <div class="overflow-x-auto">
                <table class="w-full min-w-full divide-y divide-neutral-200 text-xs dark:divide-neutral-800">
                    <thead class="bg-neutral-50 dark:bg-neutral-800/60">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 text-left font-semibold text-neutral-600 dark:text-neutral-300">Cost Center</th>
                            <th scope="col" class="px-3.5 py-2.5 text-right font-semibold text-neutral-600 dark:text-neutral-300">Allocated</th>
                            <th scope="col" class="px-3.5 py-2.5 text-right font-semibold text-neutral-600 dark:text-neutral-300">Soft / Hard Encumbered</th>
                            <th scope="col" class="px-3.5 py-2.5 text-right font-semibold text-neutral-600 dark:text-neutral-300">Spent</th>
                            <th scope="col" class="px-3.5 py-2.5 text-right font-semibold text-neutral-600 dark:text-neutral-300">Available</th>
                            <th scope="col" class="px-4 py-2.5 text-right font-semibold text-neutral-600 dark:text-neutral-300">Set FY {{ $fiscalYear }} Allocation</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                        @forelse ($rows as $row)
                            @php
                                $center = $row['cost_center'];
                                $util = min(100, max(0, (float) $row['utilization']));
                                $barTone = $util >= 90 ? 'bg-rose-500' : ($util >= 70 ? 'bg-amber-500' : 'bg-emerald-500');
                            @endphp
                            <tr class="transition-colors hover:bg-neutral-50/70 dark:hover:bg-neutral-800/40">
                                <td class="px-4 py-3">
                                    <div class="font-semibold text-neutral-900 dark:text-neutral-100">{{ $center->name }}</div>
                                    <div class="mt-0.5 text-[11px] text-neutral-500 dark:text-neutral-400">
                                        <span class="font-mono">{{ $center->code }}</span>
                                        @if ($center->department)
                                            &middot; {{ $center->department }}
                                        @endif
                                    </div>
                                    @if ($row['allocated'] !== null)
                                        <div class="mt-1.5 flex items-center gap-2">
                                            <div class="h-1.5 w-28 overflow-hidden rounded-full bg-neutral-200 dark:bg-neutral-700">
                                                <div class="h-full rounded-full {{ $barTone }}" style="width: {{ $util }}%"></div>
                                            </div>
                                            <span class="text-[10px] font-semibold tabular-nums text-neutral-500 dark:text-neutral-400">{{ number_format($util, 1) }}% used</span>
                                        </div>
                                    @else
                                        <span class="mt-1 inline-block text-[11px] font-semibold text-amber-700 dark:text-amber-300">Not configured for FY {{ $fiscalYear }}</span>
                                    @endif
                                </td>
                                <td class="px-3.5 py-3 text-right font-mono font-semibold tabular-nums text-neutral-900 dark:text-neutral-100 whitespace-nowrap">
                                    {{ $row['allocated'] !== null ? '₱'.number_format($row['allocated'], 2) : '—' }}
                                </td>
                                <td class="px-3.5 py-3 text-right font-mono tabular-nums text-neutral-700 dark:text-neutral-300 whitespace-nowrap">
                                    <div>Soft: &#8369;{{ number_format($row['soft_encumbered'], 2) }}</div>
                                    <div class="text-amber-700 dark:text-amber-300">Hard: &#8369;{{ number_format($row['hard_encumbered'], 2) }}</div>
                                </td>
                                <td class="px-3.5 py-3 text-right font-mono tabular-nums text-neutral-700 dark:text-neutral-300 whitespace-nowrap">
                                    &#8369;{{ number_format($row['spent'], 2) }}
                                </td>
                                <td class="px-3.5 py-3 text-right font-mono font-semibold tabular-nums {{ $row['available'] > 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-neutral-500 dark:text-neutral-400' }} whitespace-nowrap">
                                    &#8369;{{ number_format($row['available'], 2) }}
                                </td>
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    @can(\App\Enums\Permission::ManageProcurement->value)
                                        <form method="POST" action="{{ route('inventory.finance.budgets.save') }}" class="inline-flex items-center justify-end gap-1.5">
                                            @csrf
                                            <input type="hidden" name="cost_center_id" value="{{ $center->id }}" />
                                            <input type="hidden" name="fiscal_year" value="{{ $fiscalYear }}" />
                                            <label class="sr-only" for="budget-{{ $center->id }}">FY {{ $fiscalYear }} budget for {{ $center->name }}</label>
                                            <input
                                                id="budget-{{ $center->id }}"
                                                type="number"
                                                name="allocated_budget"
                                                step="0.01"
                                                min="{{ $row['committed_floor'] }}"
                                                value="{{ $row['allocated'] !== null ? number_format($row['allocated'], 2, '.', '') : '' }}"
                                                placeholder="0.00"
                                                required
                                                class="w-36 rounded-lg border border-neutral-300 bg-white px-2.5 py-1.5 text-right font-mono text-xs text-neutral-900 shadow-2xs focus:border-primary-500 focus:ring-1 focus:ring-primary-500 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-100"
                                            />
                                            <x-ui.button type="submit" size="sm" data-loading-text="Saving...">Save</x-ui.button>
                                        </form>
                                    @else
                                        <span class="text-[11px] text-neutral-400 dark:text-neutral-500">Read-only</span>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <x-ui.table.empty colspan="6" artwork="finance" title="No active cost centers" message="Active hospital cost centers will appear here for fiscal-year budgeting." />
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-ui.card>
    </div>
</x-app-layout>
