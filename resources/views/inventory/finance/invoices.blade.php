<x-app-layout full-width>
    <x-slot:title>Supplier Invoices &amp; 3-Way Match</x-slot:title>

    <div class="space-y-4">
        <x-ui.page-header
            title="Supplier Invoices &amp; 3-Way Match"
            subtitle="Review vendor invoices against PO pricing and accepted GRN quantities, and monitor Finance AP payment status."
            :breadcrumbs="[
                'Home' => route(\App\Support\AuthenticationContext::dashboardRoute()),
                'Procurement & Sourcing' => route('inventory.purchases'),
                'Supplier Invoices' => null,
            ]"
        >
            <x-slot:actions>
                <x-ui.button variant="secondary" size="sm" icon="arrow-left" :href="route('inventory.purchases')">
                    Procurement Hub
                </x-ui.button>
                <x-ui.button variant="secondary" size="sm" icon="currency-dollar" :href="route('inventory.finance.budgets')">
                    Cost-Center Budgets
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        {{-- KPI Summary Row --}}
        <div class="grid grid-cols-1 gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
            <div class="flex flex-col justify-between rounded-xl border border-neutral-200/90 bg-white p-5 shadow-xs dark:border-neutral-800 dark:bg-neutral-900/95">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-bold uppercase tracking-wider text-primary-700 sm:text-sm dark:text-primary-300">Total Invoices</p>
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-primary-700 ring-1 ring-primary-200/80 dark:bg-primary-950/70 dark:text-primary-300 dark:ring-primary-800/50">
                        <x-ui.icon name="document-text" class="h-5 w-5" />
                    </span>
                </div>
                <div class="mt-3 flex items-baseline gap-1.5">
                    <span class="text-3xl font-black tracking-tight tabular-nums text-neutral-950 sm:text-4xl dark:text-white">{{ number_format($summary['total']) }}</span>
                    <span class="text-sm font-bold text-neutral-500 dark:text-neutral-400">submitted</span>
                </div>
                <div class="mt-3.5 border-t border-neutral-100 pt-2.5 dark:border-neutral-800/80">
                    <span class="text-xs font-medium text-neutral-600 dark:text-neutral-300">All vendor-submitted invoices</span>
                </div>
            </div>

            <div class="flex flex-col justify-between rounded-xl border border-neutral-200/90 bg-white p-5 shadow-xs dark:border-neutral-800 dark:bg-neutral-900/95">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-bold uppercase tracking-wider text-emerald-700 sm:text-sm dark:text-emerald-300">Ready for AP</p>
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200/80 dark:bg-emerald-950/70 dark:text-emerald-300 dark:ring-emerald-800/50">
                        <x-ui.icon name="check-circle" class="h-5 w-5" />
                    </span>
                </div>
                <div class="mt-3 flex items-baseline gap-1.5">
                    <span class="text-3xl font-black tracking-tight tabular-nums text-emerald-600 sm:text-4xl dark:text-emerald-400">{{ number_format($summary['ready']) }}</span>
                    <span class="text-sm font-bold text-neutral-500 dark:text-neutral-400">matched</span>
                </div>
                <div class="mt-3.5 border-t border-neutral-100 pt-2.5 dark:border-neutral-800/80">
                    <span class="text-xs font-medium text-neutral-600 dark:text-neutral-300">3-way matched or Finance-approved</span>
                </div>
            </div>

            <div class="flex flex-col justify-between rounded-xl border border-neutral-200/90 bg-white p-5 shadow-xs dark:border-neutral-800 dark:bg-neutral-900/95">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-bold uppercase tracking-wider {{ $summary['exceptions'] > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-neutral-600 dark:text-neutral-300' }} sm:text-sm">Exceptions / Disputed</p>
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl {{ $summary['exceptions'] > 0 ? 'bg-rose-50 text-rose-700 ring-rose-200/80 dark:bg-rose-950/70 dark:text-rose-300 dark:ring-rose-800/50' : 'bg-neutral-100 text-neutral-500 ring-neutral-200/80 dark:bg-neutral-800 dark:text-neutral-400 dark:ring-neutral-700' }} ring-1">
                        <x-ui.icon name="exclamation-triangle" class="h-5 w-5" />
                    </span>
                </div>
                <div class="mt-3 flex items-baseline gap-1.5">
                    <span class="text-3xl font-black tracking-tight tabular-nums {{ $summary['exceptions'] > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-neutral-400 dark:text-neutral-500' }} sm:text-4xl">{{ number_format($summary['exceptions']) }}</span>
                    <span class="text-sm font-bold text-neutral-500 dark:text-neutral-400">open</span>
                </div>
                <div class="mt-3.5 border-t border-neutral-100 pt-2.5 dark:border-neutral-800/80">
                    <span class="text-xs font-medium text-neutral-600 dark:text-neutral-300">Quantity or unit-price variances</span>
                </div>
            </div>

            <div class="flex flex-col justify-between rounded-xl border border-neutral-200/90 bg-white p-5 shadow-xs dark:border-neutral-800 dark:bg-neutral-900/95">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-bold uppercase tracking-wider text-indigo-700 sm:text-sm dark:text-indigo-300">Paid by Finance</p>
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700 ring-1 ring-indigo-200/80 dark:bg-indigo-950/70 dark:text-indigo-300 dark:ring-indigo-800/50">
                        <x-ui.icon name="currency-dollar" class="h-5 w-5" />
                    </span>
                </div>
                <div class="mt-3 flex items-baseline gap-1.5">
                    <span class="truncate text-2xl font-black tracking-tight tabular-nums text-neutral-950 sm:text-3xl dark:text-white">&#8369;{{ number_format($summary['paid_total'], 2) }}</span>
                </div>
                <div class="mt-3.5 border-t border-neutral-100 pt-2.5 dark:border-neutral-800/80">
                    <span class="text-xs font-medium text-neutral-600 dark:text-neutral-300">{{ number_format($summary['paid_count']) }} {{ str('invoice')->plural($summary['paid_count']) }} settled</span>
                </div>
            </div>
        </div>

        {{-- Invoices Table Card --}}
        <x-ui.card :padding="false" title="Submitted Supplier Invoices" subtitle="Inspect HIMS 3-way match results, resolve exceptions, and track Finance DV/payment callbacks.">
            <form method="GET" action="{{ route('inventory.finance.invoices') }}" class="border-b border-neutral-200/80 bg-neutral-50/60 p-4 sm:px-5 dark:border-neutral-800 dark:bg-neutral-900/60">
                <div class="flex flex-col gap-2.5 sm:flex-row sm:flex-wrap sm:items-center">
                    <div class="relative min-w-0 flex-1 sm:min-w-64">
                        <label for="finance-invoice-search" class="sr-only">Search supplier invoices</label>
                        <x-ui.icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-neutral-400" />
                        <input id="finance-invoice-search" name="search" type="search" value="{{ $filters['search'] }}"
                               placeholder="Search HIMS ref, invoice #, PO #, DV #, or supplier..."
                               class="block w-full rounded-lg border border-neutral-300 bg-white py-2 pl-9 pr-3 text-xs text-neutral-900 shadow-2xs placeholder:text-neutral-400 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-100" />
                    </div>
                    <div class="w-full sm:w-48 shrink-0">
                        <label for="finance-invoice-status" class="sr-only">Match status</label>
                        <select id="finance-invoice-status" name="status" class="block w-full rounded-lg border border-neutral-300 bg-white py-2 pl-3 pr-8 text-xs text-neutral-900 shadow-2xs focus:border-primary-500 focus:ring-1 focus:ring-primary-500 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-100">
                            <option value="">All match statuses</option>
                            @foreach ($statusOptions as $value => $label)
                                <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="w-full sm:w-52 shrink-0">
                        <label for="finance-payment-status" class="sr-only">Finance payment status</label>
                        <select id="finance-payment-status" name="finance_status" class="block w-full rounded-lg border border-neutral-300 bg-white py-2 pl-3 pr-8 text-xs text-neutral-900 shadow-2xs focus:border-primary-500 focus:ring-1 focus:ring-primary-500 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-100">
                            <option value="">All Finance statuses</option>
                            @foreach ($financeStatusOptions as $value => $label)
                                <option value="{{ $value }}" @selected($filters['finance_status'] === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="flex items-center gap-1.5 shrink-0">
                        <x-ui.button type="submit" size="sm">Apply</x-ui.button>
                        @if ($filters['search'] !== '' || $filters['status'] !== null || $filters['finance_status'] !== null)
                            <x-ui.button variant="ghost" size="sm" :href="route('inventory.finance.invoices')">Clear</x-ui.button>
                        @endif
                    </div>
                </div>
            </form>

            @if ($errors->any())
                <div class="border-b border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-300">
                    {{ $errors->first() }}
                </div>
            @endif

            <div class="overflow-x-auto">
                <table class="w-full min-w-full divide-y divide-neutral-200 text-xs dark:divide-neutral-800">
                    <thead class="bg-neutral-50 dark:bg-neutral-800/60">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 text-left font-semibold text-neutral-600 dark:text-neutral-300">Invoice &amp; HIMS Ref</th>
                            <th scope="col" class="px-3.5 py-2.5 text-left font-semibold text-neutral-600 dark:text-neutral-300">PO &amp; Supplier</th>
                            <th scope="col" class="px-3.5 py-2.5 text-right font-semibold text-neutral-600 dark:text-neutral-300">Amount</th>
                            <th scope="col" class="px-3.5 py-2.5 text-left font-semibold text-neutral-600 dark:text-neutral-300">3-Way Match</th>
                            <th scope="col" class="px-3.5 py-2.5 text-left font-semibold text-neutral-600 dark:text-neutral-300">Finance AP / DV</th>
                            <th scope="col" class="px-4 py-2.5 text-right font-semibold text-neutral-600 dark:text-neutral-300">Review Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                        @forelse ($invoices as $invoice)
                            <tr class="align-top transition-colors hover:bg-neutral-50/70 dark:hover:bg-neutral-800/40">
                                <td class="px-4 py-3">
                                    <div class="font-mono font-semibold text-neutral-900 dark:text-neutral-100">{{ $invoice->hims_invoice_reference ?? '—' }}</div>
                                    <div class="mt-0.5 text-[11px] text-neutral-500 dark:text-neutral-400">
                                        Official #: <span class="font-mono text-neutral-700 dark:text-neutral-300">{{ $invoice->invoice_number }}</span>
                                    </div>
                                    <div class="mt-0.5 text-[11px] text-neutral-400 dark:text-neutral-500">
                                        Dated {{ $invoice->invoice_date?->format('M j, Y') ?? '—' }}
                                    </div>
                                </td>
                                <td class="px-3.5 py-3">
                                    <div class="font-mono font-semibold text-primary-700 dark:text-primary-300">{{ $invoice->purchaseOrder?->po_number ?? '—' }}</div>
                                    <div class="mt-0.5 text-neutral-800 dark:text-neutral-200">{{ $invoice->supplier?->name ?? 'Unknown supplier' }}</div>
                                    @if ($invoice->purchaseOrder?->costCenter)
                                        <div class="mt-0.5 text-[11px] text-neutral-500 dark:text-neutral-400">
                                            {{ $invoice->purchaseOrder->costCenter->name }} ({{ $invoice->purchaseOrder->costCenter->code }})
                                        </div>
                                    @endif
                                    @if ($invoice->lines->isNotEmpty())
                                        <div class="mt-1.5 space-y-0.5 text-[11px] text-neutral-500 dark:text-neutral-400">
                                            @foreach ($invoice->lines as $line)
                                                <div>
                                                    {{ $line->purchaseOrderLine?->item?->name ?? 'PO Line #'.$line->po_line_id }}
                                                    &middot; <span class="tabular-nums">{{ number_format($line->quantity) }}</span> @ &#8369;{{ number_format((float) $line->unit_price, 2) }}
                                                    @if ($line->match_status === 'exception')
                                                        <span class="font-semibold text-rose-600 dark:text-rose-400">(Variance)</span>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </td>
                                <td class="px-3.5 py-3 text-right font-mono font-semibold tabular-nums text-neutral-900 dark:text-neutral-100 whitespace-nowrap">
                                    &#8369;{{ number_format((float) $invoice->total_amount, 2) }}
                                </td>
                                <td class="px-3.5 py-3">
                                    <x-ui.badge :status="$invoice->status" dot />
                                    @if (filled($invoice->match_notes))
                                        <p class="mt-1 max-w-xs text-[11px] leading-snug text-neutral-500 dark:text-neutral-400">{{ $invoice->match_notes }}</p>
                                    @endif
                                </td>
                                <td class="px-3.5 py-3">
                                    @if (filled($invoice->finance_status))
                                        <x-ui.badge :status="$invoice->finance_status" dot>{{ \Illuminate\Support\Str::headline($invoice->finance_status) }}</x-ui.badge>
                                        <div class="mt-1 space-y-0.5 text-[11px] text-neutral-500 dark:text-neutral-400">
                                            @if (filled($invoice->finance_voucher_number))
                                                <div>DV: <span class="font-mono text-neutral-700 dark:text-neutral-300">{{ $invoice->finance_voucher_number }}</span></div>
                                            @endif
                                            @if ($invoice->finance_paid_amount !== null)
                                                <div class="font-mono font-semibold text-emerald-700 dark:text-emerald-300">Paid: &#8369;{{ number_format((float) $invoice->finance_paid_amount, 2) }}</div>
                                            @endif
                                            @if ($invoice->finance_paid_at)
                                                <div>{{ $invoice->finance_paid_at->timezone(config('app.timezone'))->format('M j, Y') }}</div>
                                            @endif
                                        </div>
                                    @else
                                        <span class="text-[11px] text-neutral-400 dark:text-neutral-500">Awaiting Finance sync</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-right">
                                    @can(\App\Enums\Permission::ApprovePurchaseOrder->value)
                                        @if ($invoice->finance_status === 'paid')
                                            <span class="text-[11px] font-medium text-neutral-400 dark:text-neutral-500">Settled</span>
                                        @else
                                            <div class="inline-flex flex-col items-end gap-1.5" x-data="{ disputing: false }">
                                                <div class="flex items-center gap-1.5">
                                                    @if ($invoice->status !== 'approved')
                                                        <form method="POST" action="{{ route('inventory.finance.invoices.review', $invoice) }}">
                                                            @csrf
                                                            <input type="hidden" name="decision" value="approve" />
                                                            <x-ui.button type="submit" variant="primary" size="sm" data-loading-text="Approving...">
                                                                Approve
                                                            </x-ui.button>
                                                        </form>
                                                    @endif
                                                    @if ($invoice->status !== 'disputed')
                                                        <x-ui.button type="button" variant="secondary" size="sm" @click="disputing = !disputing">
                                                            Dispute
                                                        </x-ui.button>
                                                    @endif
                                                </div>
                                                <form x-show="disputing" x-cloak method="POST" action="{{ route('inventory.finance.invoices.review', $invoice) }}" class="mt-1 flex w-60 flex-col gap-1.5 rounded-lg border border-neutral-200 bg-neutral-50 p-2 text-left dark:border-neutral-700 dark:bg-neutral-800">
                                                    @csrf
                                                    <input type="hidden" name="decision" value="dispute" />
                                                    <label class="text-[11px] font-semibold text-neutral-700 dark:text-neutral-200">Dispute reason</label>
                                                    <input type="text" name="review_notes" required maxlength="500" placeholder="Specify price or quantity discrepancy..."
                                                           class="w-full rounded-md border border-neutral-300 bg-white px-2 py-1 text-xs text-neutral-900 dark:border-neutral-600 dark:bg-neutral-900 dark:text-neutral-100" />
                                                    <div class="flex justify-end gap-1">
                                                        <button type="button" @click="disputing = false" class="rounded px-2 py-1 text-[11px] text-neutral-500 hover:text-neutral-800 dark:text-neutral-400">Cancel</button>
                                                        <x-ui.button type="submit" variant="danger" size="sm" data-loading-text="Saving...">Confirm Dispute</x-ui.button>
                                                    </div>
                                                </form>
                                            </div>
                                        @endif
                                    @else
                                        <span class="text-[11px] text-neutral-400 dark:text-neutral-500">Read-only</span>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <x-ui.table.empty colspan="6" artwork="finance" title="No supplier invoices found" message="Vendor-submitted invoices and 3-way match results will appear here." />
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($invoices->hasPages())
                <div class="border-t border-neutral-200 px-4 py-3 sm:px-5 dark:border-neutral-800">
                    {{ $invoices->onEachSide(1)->links() }}
                </div>
            @endif
        </x-ui.card>
    </div>
</x-app-layout>
