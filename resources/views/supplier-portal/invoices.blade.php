<x-layouts.supplier title="Invoices">
    <div data-invoices-header>
        <style>
            [data-invoices-header] .hims-page-header {
                --hims-header-image: url('{{ asset('img/hims-supplier-invoices-hero-day.png') }}');
            }

            .dark [data-invoices-header] .hims-page-header {
                --hims-header-image: url('{{ asset('img/hims-supplier-invoices-hero-night.png') }}');
            }
        </style>

        <x-ui.page-header
            title="Invoices"
            subtitle="Submit invoices against accepted receipts and track Finance payment status."
        />
    </div>

    @can('supplier_manage_invoices')
        @php
            $invoiceOrderLines = $orders->mapWithKeys(fn ($order) => [
                (string) $order->id => $order->lines->map(fn ($line) => [
                    'id' => (string) $line->id,
                    'item_name' => $line->item?->name ?? 'PO item',
                    'accepted_quantity' => (int) $line->accepted_quantity,
                    'invoiced_quantity' => (int) $line->invoiced_quantity,
                    'remaining_quantity' => max(0, (int) $line->accepted_quantity - (int) $line->invoiced_quantity),
                    'unit_price' => number_format((float) $line->unit_price, 2, '.', ''),
                    'unit' => $line->purchase_unit ?: ($line->item?->unit ?: 'units'),
                ])->values()->all(),
            ])->all();

            $extraOldRows = array_slice(is_array(old('lines')) ? array_values(old('lines')) : [], 1);
        @endphp

        <x-ui.card title="Submit invoice" class="mt-6">
            <form
                method="POST"
                action="{{ route('supplier.invoices.store') }}"
                class="space-y-4"
                x-data="{
                    canSubmit: false,
                    orderLines: @js($invoiceOrderLines),
                    selectedPoId: @js((string) old('purchase_order_id', $orders->first()?->id ?? '')),
                    selectedLineId: @js((string) old('lines.0.po_line_id', '')),
                    quantity: @js((string) old('lines.0.quantity', '')),
                    unitPrice: @js((string) old('lines.0.unit_price', '')),
                    extraRows: @js($extraOldRows),
                    get availableLines() {
                        return this.orderLines[this.selectedPoId] ?? [];
                    },
                    get selectedLine() {
                        return this.availableLines.find((line) => line.id === String(this.selectedLineId)) ?? null;
                    },
                    findLine(lineId) {
                        return this.availableLines.find((line) => line.id === String(lineId)) ?? null;
                    },
                    initializeLine() {
                        const lineIsAvailable = this.availableLines.some((line) => line.id === String(this.selectedLineId));

                        if (!lineIsAvailable) {
                            this.selectedLineId = this.availableLines.length === 1 ? this.availableLines[0].id : '';
                        }

                        this.applyLineDefaults(false);
                    },
                    applyLineDefaults(force = true) {
                        if (!this.selectedLine) {
                            return;
                        }

                        const defaultQty = this.selectedLine.remaining_quantity > 0
                            ? this.selectedLine.remaining_quantity
                            : this.selectedLine.accepted_quantity;

                        if (force || this.quantity === '') {
                            this.quantity = String(defaultQty);
                        }

                        if (force || this.unitPrice === '') {
                            this.unitPrice = this.selectedLine.unit_price;
                        }
                    },
                    onExtraLineChange(index) {
                        const matched = this.findLine(this.extraRows[index]?.po_line_id);
                        if (!matched) return;
                        this.extraRows[index].quantity = String(matched.remaining_quantity > 0 ? matched.remaining_quantity : matched.accepted_quantity);
                        this.extraRows[index].unit_price = matched.unit_price;
                        this.refreshValidity();
                    },
                    addExtraRow() {
                        this.extraRows.push({ po_line_id: '', quantity: '', unit_price: '' });
                        this.refreshValidity();
                    },
                    removeExtraRow(index) {
                        this.extraRows.splice(index, 1);
                        this.refreshValidity();
                    },
                    changeOrder() {
                        this.selectedLineId = '';
                        this.quantity = '';
                        this.unitPrice = '';
                        this.extraRows = [];
                        this.initializeLine();
                        this.refreshValidity();
                    },
                    get estimatedTotal() {
                        const primary = (parseFloat(this.quantity) || 0) * (parseFloat(this.unitPrice) || 0);
                        const extras = this.extraRows.reduce((sum, row) => sum + ((parseFloat(row.quantity) || 0) * (parseFloat(row.unit_price) || 0)), 0);
                        return primary + extras;
                    },
                    refreshValidity() {
                        this.$nextTick(() => this.canSubmit = this.$el.checkValidity());
                    },
                }"
                x-init="initializeLine(); refreshValidity()"
                x-on:input="refreshValidity()"
                x-on:change="refreshValidity()"
            >
                @csrf

                <div class="grid gap-4 md:grid-cols-3">
                    <x-ui.field
                        name="purchase_order_id"
                        label="Purchase order"
                        type="select"
                        :options="$orders->pluck('po_number', 'id')->all()"
                        x-model="selectedPoId"
                        x-on:change="changeOrder()"
                        required
                    />
                    <x-ui.field
                        name="invoice_number"
                        label="Supplier invoice number"
                        hint="Enter the exact number printed on the supplier's official invoice."
                        required
                    />
                    <x-ui.field name="invoice_date" label="Invoice date" type="date" :max="today()->toDateString()" required />
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-sm text-neutral-600 dark:text-neutral-300">A unique HIMS invoice reference is generated automatically after submission. Select a PO item; its remaining un-invoiced accepted quantity and PO unit price will be filled in automatically.</p>
                    <button
                        type="button"
                        x-show="availableLines.length > (1 + extraRows.length)"
                        @click="addExtraRow()"
                        class="inline-flex shrink-0 cursor-pointer items-center gap-1 rounded-lg border border-neutral-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-neutral-700 shadow-2xs transition hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200 dark:hover:bg-neutral-700"
                    >
                        <x-ui.icon name="plus" class="h-3.5 w-3.5" />
                        <span>Add PO line</span>
                    </button>
                </div>

                <div class="grid gap-4 md:grid-cols-3">
                    <x-ui.field
                        name="lines[0][po_line_id]"
                        label="PO item"
                        type="select"
                        x-model="selectedLineId"
                        x-on:change="applyLineDefaults(); refreshValidity()"
                        required
                    >
                        <option value="">Select a PO item</option>
                        <template x-for="line in availableLines" x-bind:key="line.id">
                            <option
                                x-bind:value="line.id"
                                x-bind:selected="line.id === String(selectedLineId)"
                                x-text="`${line.item_name} — remaining ${line.remaining_quantity}/${line.accepted_quantity} ${line.unit} @ PHP ${line.unit_price}`"
                            ></option>
                        </template>
                    </x-ui.field>
                    <x-ui.field
                        name="lines[0][quantity]"
                        label="Quantity"
                        type="number"
                        min="1"
                        hint="Defaults to the remaining un-invoiced accepted quantity; edit only if the supplier invoice differs."
                        x-model="quantity"
                        required
                    />
                    <x-ui.field
                        name="lines[0][unit_price]"
                        label="Unit price"
                        type="number"
                        min="0"
                        step="0.01"
                        hint="Defaults to the PO unit price; edit only if the supplier invoice differs."
                        x-model="unitPrice"
                        required
                    />
                </div>

                <template x-for="(row, index) in extraRows" :key="index">
                    <div class="grid items-end gap-3 rounded-lg border border-neutral-200/80 bg-neutral-50/70 p-3 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)_auto] dark:border-neutral-800 dark:bg-neutral-900/50">
                        <div>
                            <label class="mb-1 block text-xs font-semibold text-neutral-700 dark:text-neutral-300" :for="`extra-po-line-${index}`">Additional PO item</label>
                            <select
                                :id="`extra-po-line-${index}`"
                                :name="`lines[${index + 1}][po_line_id]`"
                                x-model="row.po_line_id"
                                x-on:change="onExtraLineChange(index)"
                                required
                                class="block w-full rounded-lg border border-neutral-300 bg-white py-2 pl-3 pr-8 text-xs text-neutral-900 shadow-2xs focus:border-primary-500 focus:ring-1 focus:ring-primary-500 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-100"
                            >
                                <option value="">Select a PO item</option>
                                <template x-for="line in availableLines" :key="line.id">
                                    <option
                                        :value="line.id"
                                        :selected="line.id === String(row.po_line_id)"
                                        x-text="`${line.item_name} — remaining ${line.remaining_quantity}/${line.accepted_quantity} ${line.unit} @ PHP ${line.unit_price}`"
                                    ></option>
                                </template>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold text-neutral-700 dark:text-neutral-300" :for="`extra-po-qty-${index}`">Quantity</label>
                            <input
                                :id="`extra-po-qty-${index}`"
                                type="number"
                                min="1"
                                :name="`lines[${index + 1}][quantity]`"
                                x-model="row.quantity"
                                required
                                class="block w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-xs text-neutral-900 shadow-2xs focus:border-primary-500 focus:ring-1 focus:ring-primary-500 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-100"
                            />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold text-neutral-700 dark:text-neutral-300" :for="`extra-po-price-${index}`">Unit price (PHP)</label>
                            <input
                                :id="`extra-po-price-${index}`"
                                type="number"
                                min="0"
                                step="0.01"
                                :name="`lines[${index + 1}][unit_price]`"
                                x-model="row.unit_price"
                                required
                                class="block w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-xs text-neutral-900 shadow-2xs focus:border-primary-500 focus:ring-1 focus:ring-primary-500 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-100"
                            />
                        </div>
                        <div>
                            <button
                                type="button"
                                @click="removeExtraRow(index)"
                                class="inline-flex h-9 w-9 cursor-pointer items-center justify-center rounded-lg border border-neutral-200 bg-white text-neutral-500 hover:border-rose-300 hover:bg-rose-50 hover:text-rose-600 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-400 dark:hover:bg-rose-950/40 dark:hover:text-rose-400"
                                title="Remove line"
                                aria-label="Remove invoice line"
                            >
                                <x-ui.icon name="trash" class="h-4 w-4" />
                            </button>
                        </div>
                    </div>
                </template>

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="text-xs text-neutral-600 dark:text-neutral-300">
                        Estimated invoice total: <strong class="font-mono text-sm text-neutral-950 dark:text-white" x-text="'₱' + estimatedTotal.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })"></strong>
                    </div>
                    <x-ui.button type="submit" disabled x-bind:disabled="!canSubmit" data-loading-text="Submitting invoice...">Submit invoice</x-ui.button>
                </div>
            </form>
        </x-ui.card>
    @endcan

    <div class="mt-6">
        <x-ui.table>
            <x-slot:head>
                <x-ui.table.th>HIMS reference</x-ui.table.th>
                <x-ui.table.th>Supplier invoice</x-ui.table.th>
                <x-ui.table.th>PO</x-ui.table.th>
                <x-ui.table.th>Total</x-ui.table.th>
                <x-ui.table.th>Match status</x-ui.table.th>
                <x-ui.table.th>Finance payment</x-ui.table.th>
            </x-slot:head>

            @forelse($invoices as $invoice)
                <x-ui.table.row>
                    <x-ui.table.td class="font-mono text-xs">{{ $invoice->hims_invoice_reference ?? '—' }}</x-ui.table.td>
                    <x-ui.table.td class="font-mono text-xs">{{ $invoice->invoice_number }}</x-ui.table.td>
                    <x-ui.table.td class="font-mono text-xs">{{ $invoice->purchaseOrder->po_number }}</x-ui.table.td>
                    <x-ui.table.td class="font-mono tabular-nums">&#8369;{{ number_format($invoice->total_amount, 2) }}</x-ui.table.td>
                    <x-ui.table.td>
                        <x-ui.badge :status="$invoice->status" dot />
                        @if (in_array($invoice->status, ['exception', 'disputed'], true) && filled($invoice->match_notes))
                            <p class="mt-1 max-w-xs text-[11px] text-neutral-500 dark:text-neutral-400">{{ $invoice->match_notes }}</p>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @if (filled($invoice->finance_status))
                            <x-ui.badge :status="$invoice->finance_status" dot>{{ \Illuminate\Support\Str::headline($invoice->finance_status) }}</x-ui.badge>
                            <div class="mt-1 space-y-0.5 text-[11px] text-neutral-500 dark:text-neutral-400">
                                @if (filled($invoice->finance_voucher_number))
                                    <div>DV: <span class="font-mono">{{ $invoice->finance_voucher_number }}</span></div>
                                @endif
                                @if ($invoice->finance_paid_at)
                                    <div>Paid {{ $invoice->finance_paid_at->timezone(config('app.timezone'))->format('M j, Y') }}</div>
                                @endif
                            </div>
                        @else
                            <span class="text-xs text-neutral-400 dark:text-neutral-500">Awaiting Finance</span>
                        @endif
                    </x-ui.table.td>
                </x-ui.table.row>
            @empty
                <x-ui.table.empty colspan="6" artwork="finance" title="No invoices submitted" message="Supplier invoices and matching results will appear here." />
            @endforelse
        </x-ui.table>

        <div class="mt-4">{{ $invoices->onEachSide(1)->links() }}</div>
    </div>
</x-layouts.supplier>
