<?php

namespace App\Http\Controllers\Api;

use App\Enums\AuditAction;
use App\Enums\PurchaseOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\CostCenterBudget;
use App\Models\GoodsReceiptNote;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FinanceIntegrationController extends Controller
{
    /**
     * Allowed Finance AP / disbursement statuses accepted from FMS callbacks.
     *
     * @var array<int, string>
     */
    private const FINANCE_STATUSES = [
        'pending_ap',
        'voucher_created',
        'approved_for_payment',
        'paid',
        'on_hold',
        'reversed',
    ];
    /**
     * Post-approval PO statuses visible to Finance for commitment/encumbrance tracking.
     *
     * @var array<int, string>
     */
    private const COMMITMENT_STATUSES = [
        PurchaseOrderStatus::Approved->value,
        PurchaseOrderStatus::Dispatched->value,
        PurchaseOrderStatus::Acknowledged->value,
        PurchaseOrderStatus::UnderInspection->value,
        PurchaseOrderStatus::RejectedDelivery->value,
        PurchaseOrderStatus::PartiallyFulfilled->value,
        PurchaseOrderStatus::Fulfilled->value,
        PurchaseOrderStatus::Received->value,
        PurchaseOrderStatus::Amended->value,
        PurchaseOrderStatus::Cancelled->value,
    ];

    public function commitments(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'updated_since' => ['nullable', 'date'],
            'status' => ['nullable', 'string', Rule::in(self::COMMITMENT_STATUSES)],
            'cost_center_code' => ['nullable', 'string', 'max:50'],
        ]);

        $query = PurchaseOrder::query()
            ->whereIn('status', self::COMMITMENT_STATUSES)
            ->with($this->commitmentRelations())
            ->orderBy('updated_at')
            ->orderBy('id');

        if (! empty($validated['updated_since'])) {
            $query->where('updated_at', '>=', Carbon::parse($validated['updated_since']));
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['cost_center_code'])) {
            $query->whereHas('costCenter', fn ($q) => $q->where('code', $validated['cost_center_code']));
        }

        $orders = $query->paginate((int) ($validated['per_page'] ?? 25));
        $orders->getCollection()->transform(fn (PurchaseOrder $order): array => $this->commitmentPayload($order));

        return response()->json($orders);
    }

    public function showCommitment(string $poNumber): JsonResponse
    {
        $order = PurchaseOrder::query()
            ->where('po_number', $poNumber)
            ->whereIn('status', self::COMMITMENT_STATUSES)
            ->with($this->commitmentRelations())
            ->firstOrFail();

        return response()->json(['data' => $this->commitmentPayload($order)]);
    }

    public function receipts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'updated_since' => ['nullable', 'date'],
            'po_number' => ['nullable', 'string', 'max:100'],
        ]);

        $query = GoodsReceiptNote::query()
            ->where('receipt_status', '!=', 'draft')
            ->with($this->receiptRelations())
            ->orderBy('updated_at')
            ->orderBy('id');

        if (! empty($validated['updated_since'])) {
            $query->where('updated_at', '>=', Carbon::parse($validated['updated_since']));
        }
        if (! empty($validated['po_number'])) {
            $query->whereHas('purchaseOrder', fn ($q) => $q->where('po_number', $validated['po_number']));
        }

        $receipts = $query->paginate((int) ($validated['per_page'] ?? 25));
        $receipts->getCollection()->transform(fn (GoodsReceiptNote $receipt): array => $this->receiptPayload($receipt));

        return response()->json($receipts);
    }

    public function showReceipt(string $grnNumber): JsonResponse
    {
        $receipt = GoodsReceiptNote::query()
            ->where('grn_number', $grnNumber)
            ->where('receipt_status', '!=', 'draft')
            ->with($this->receiptRelations())
            ->firstOrFail();

        return response()->json(['data' => $this->receiptPayload($receipt)]);
    }

    public function invoices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'updated_since' => ['nullable', 'date'],
            'po_number' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:50'],
        ]);

        $query = SupplierInvoice::query()
            ->with($this->invoiceRelations())
            ->orderBy('updated_at')
            ->orderBy('id');

        if (! empty($validated['updated_since'])) {
            $query->where('updated_at', '>=', Carbon::parse($validated['updated_since']));
        }
        if (! empty($validated['po_number'])) {
            $query->whereHas('purchaseOrder', fn ($q) => $q->where('po_number', $validated['po_number']));
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $invoices = $query->paginate((int) ($validated['per_page'] ?? 25));
        $invoices->getCollection()->transform(fn (SupplierInvoice $invoice): array => $this->invoicePayload($invoice));

        return response()->json($invoices);
    }

    public function showInvoice(string $invoiceNumber): JsonResponse
    {
        $invoice = $this->findInvoiceByReferenceOrNumber($invoiceNumber)
            ->with($this->invoiceRelations())
            ->firstOrFail();

        return response()->json(['data' => $this->invoicePayload($invoice)]);
    }

    public function updateCommitmentPaymentStatus(Request $request, string $poNumber, AuditLogger $audit): JsonResponse
    {
        $validated = $this->validatePaymentStatusUpdate($request);

        $result = DB::transaction(function () use ($poNumber, $validated, $audit): array {
            $order = PurchaseOrder::query()
                ->where('po_number', $poNumber)
                ->whereIn('status', self::COMMITMENT_STATUSES)
                ->lockForUpdate()
                ->firstOrFail();

            $updates = $this->resolveFinanceUpdates($order, $validated, includeOrsBurs: true);
            if ($updates === null) {
                return ['order' => $order->load($this->commitmentRelations()), 'unchanged' => true];
            }

            $oldValues = $this->financeAuditSnapshot($order);
            $order->update($updates);

            $audit->record(
                action: AuditAction::UpdatedFinancePaymentStatus,
                target: $order,
                description: "Finance updated payment status for PO {$order->po_number} to {$order->finance_status}.",
                targetName: $order->po_number,
                oldValues: $oldValues,
                newValues: $this->financeAuditSnapshot($order),
                source: 'finance_integration',
            );

            return ['order' => $order->fresh($this->commitmentRelations()), 'unchanged' => false];
        });

        return response()->json([
            'data' => $this->commitmentPayload($result['order']),
            'unchanged' => $result['unchanged'],
        ]);
    }

    public function updateInvoicePaymentStatus(Request $request, string $invoiceNumber, AuditLogger $audit): JsonResponse
    {
        $validated = $this->validatePaymentStatusUpdate($request);

        $result = DB::transaction(function () use ($invoiceNumber, $validated, $audit): array {
            $invoice = $this->findInvoiceByReferenceOrNumber($invoiceNumber)
                ->lockForUpdate()
                ->firstOrFail();

            $updates = $this->resolveFinanceUpdates($invoice, $validated, includeOrsBurs: false);
            if ($updates === null) {
                return ['invoice' => $invoice->load($this->invoiceRelations()), 'unchanged' => true];
            }

            $oldValues = $this->financeAuditSnapshot($invoice);
            $invoice->update($updates);

            if ($invoice->purchase_order_id) {
                $order = PurchaseOrder::query()->whereKey($invoice->purchase_order_id)->lockForUpdate()->first();
                if ($order && in_array($order->status, self::COMMITMENT_STATUSES, true)) {
                    $poUpdates = $updates;
                    if (filled($validated['ors_burs_number'] ?? null)) {
                        $poUpdates['ors_burs_number'] = trim((string) $validated['ors_burs_number']);
                    }
                    $order->update($poUpdates);
                }
            }

            $audit->record(
                action: AuditAction::UpdatedFinancePaymentStatus,
                target: $invoice,
                description: "Finance updated payment status for invoice {$invoice->invoice_number} to {$invoice->finance_status}.",
                targetName: $invoice->invoice_number,
                oldValues: $oldValues,
                newValues: $this->financeAuditSnapshot($invoice),
                source: 'finance_integration',
            );

            return ['invoice' => $invoice->fresh($this->invoiceRelations()), 'unchanged' => false];
        });

        return response()->json([
            'data' => $this->invoicePayload($result['invoice']),
            'unchanged' => $result['unchanged'],
        ]);
    }

    public function budgets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'cost_center_code' => ['nullable', 'string', 'max:50'],
        ]);

        $query = CostCenterBudget::query()
            ->with('costCenter:id,code,name,department,is_active')
            ->orderByDesc('fiscal_year')
            ->orderBy('id');

        if (! empty($validated['fiscal_year'])) {
            $query->where('fiscal_year', (int) $validated['fiscal_year']);
        }
        if (! empty($validated['cost_center_code'])) {
            $query->whereHas('costCenter', fn ($q) => $q->where('code', $validated['cost_center_code']));
        }

        $budgets = $query->paginate((int) ($validated['per_page'] ?? 25));
        $budgets->getCollection()->transform(fn (CostCenterBudget $budget): array => [
            'fiscal_year' => (int) $budget->fiscal_year,
            'currency' => $budget->currency ?: 'PHP',
            'cost_center' => $budget->costCenter ? [
                'id' => $budget->costCenter->id,
                'code' => $budget->costCenter->code,
                'name' => $budget->costCenter->name,
                'department' => $budget->costCenter->department,
                'is_active' => (bool) $budget->costCenter->is_active,
            ] : null,
            'allocated_budget' => round((float) $budget->allocated_budget, 2),
            'soft_encumbered' => round((float) $budget->soft_encumbered, 2),
            'hard_encumbered' => round((float) $budget->hard_encumbered, 2),
            'spent_amount' => round((float) $budget->spent_amount, 2),
            'total_committed' => round($budget->totalCommitted(), 2),
            'available_budget' => round($budget->availableBudget(), 2),
            'utilization_percentage' => $budget->utilizationPercentage(),
            'updated_at' => $budget->updated_at?->toISOString(),
        ]);

        return response()->json($budgets);
    }

    /** @return array<int, string> */
    private function commitmentRelations(): array
    {
        return [
            'supplier:id,name,trade_name',
            'costCenter:id,code,name,department',
            'purchaseRequest:id,pr_number',
            'lines.item:id,sku,name,unit',
            'lines.purchaseRequestLine:id,gl_account_code',
        ];
    }

    /** @return array<string, mixed> */
    private function commitmentPayload(PurchaseOrder $order): array
    {
        return [
            'po_number' => $order->po_number,
            'status' => $order->status,
            'pr_number' => $order->purchaseRequest?->pr_number,
            'ors_burs_number' => $order->ors_burs_number,
            'fund_cluster' => $order->fund_cluster,
            'entity_name' => $order->entity_name,
            'mode_of_procurement' => $order->mode_of_procurement,
            'currency' => $order->currency ?: 'PHP',
            'exchange_rate' => $order->exchange_rate !== null ? (float) $order->exchange_rate : 1.0,
            'total_amount' => $order->grandTotal(),
            'total_encumbered_amount' => round((float) ($order->total_encumbered_amount ?? 0), 2),
            'payment_terms' => $order->payment_terms,
            'delivery_date' => $order->delivery_date?->toDateString(),
            'requested_at' => $order->requested_at?->toISOString(),
            'dispatched_at' => $order->dispatched_at?->toISOString(),
            'received_at' => $order->received_at?->toISOString(),
            'updated_at' => $order->updated_at?->toISOString(),
            'supplier' => $order->supplier ? [
                'id' => $order->supplier->id,
                'name' => $order->supplier->name,
                'trade_name' => $order->supplier->trade_name,
            ] : null,
            'cost_center' => $order->costCenter ? [
                'id' => $order->costCenter->id,
                'code' => $order->costCenter->code,
                'name' => $order->costCenter->name,
                'department' => $order->costCenter->department,
            ] : null,
            'lines' => $order->lines->map(fn ($line): array => [
                'po_line_id' => $line->id,
                'line_number' => $line->line_number,
                'sku' => $line->item?->sku,
                'name' => $line->item?->name,
                'gl_account_code' => $line->purchaseRequestLine?->gl_account_code,
                'purchase_unit' => $line->purchase_unit ?: $line->item?->unit,
                'ordered_quantity' => $line->ordered_quantity,
                'received_quantity' => $line->received_quantity,
                'accepted_quantity' => $line->accepted_quantity,
                'rejected_quantity' => $line->rejected_quantity,
                'invoiced_quantity' => $line->invoiced_quantity,
                'unit_price' => round((float) $line->unit_price, 2),
                'total_line_amount' => $line->lineTotal(),
                'line_status' => $line->line_status,
            ])->values()->all(),
            'finance' => $this->financePayload($order),
            'payment_status_callback' => [
                'method' => 'PATCH',
                'path' => '/api/v1/integrations/finance/commitments/'.$order->po_number.'/payment-status',
            ],
        ];
    }

    /** @return array<int, string> */
    private function receiptRelations(): array
    {
        return [
            'purchaseOrder:id,po_number,currency,cost_center_id',
            'purchaseOrder.costCenter:id,code,name,department',
            'shipment:id,shipment_number',
            'supplier:id,name,trade_name',
            'inspectionAcceptanceReport',
            'lines.item:id,sku,name,unit',
        ];
    }

    /** @return array<string, mixed> */
    private function receiptPayload(GoodsReceiptNote $receipt): array
    {
        $iar = $receipt->inspectionAcceptanceReport;

        return [
            'grn_number' => $receipt->grn_number,
            'receipt_status' => $receipt->receipt_status,
            'delivery_status' => $receipt->delivery_status,
            'received_at' => $receipt->received_at?->toISOString(),
            'updated_at' => $receipt->updated_at?->toISOString(),
            'po_number' => $receipt->purchaseOrder?->po_number,
            'currency' => $receipt->purchaseOrder?->currency ?: 'PHP',
            'shipment_number' => $receipt->shipment?->shipment_number,
            'dr_number' => $receipt->dr_number,
            'sales_invoice_number' => $receipt->sales_invoice_number,
            'waybill_number' => $receipt->waybill_number,
            'packing_slip_number' => $receipt->packing_slip_number,
            'supplier' => $receipt->supplier ? [
                'id' => $receipt->supplier->id,
                'name' => $receipt->supplier->name,
                'trade_name' => $receipt->supplier->trade_name,
            ] : null,
            'cost_center' => $receipt->purchaseOrder?->costCenter ? [
                'id' => $receipt->purchaseOrder->costCenter->id,
                'code' => $receipt->purchaseOrder->costCenter->code,
                'name' => $receipt->purchaseOrder->costCenter->name,
                'department' => $receipt->purchaseOrder->costCenter->department,
            ] : null,
            'iar' => $iar ? [
                'iar_number' => $iar->iar_number,
                'status' => $iar->status,
                'inspection_status' => $iar->inspection_status,
                'iar_date' => $iar->iar_date?->toDateString(),
                'inspection_date' => $iar->inspection_date?->toDateString(),
                'acceptance_date' => $iar->acceptance_date?->toDateString(),
                'days_delayed' => $iar->days_delayed,
                'liquidated_damages_amount' => round((float) ($iar->liquidated_damages_amount ?? 0), 2),
                'coa_transmitted_at' => $iar->coa_transmitted_at?->toDateString(),
            ] : null,
            'lines' => $receipt->lines->map(fn ($line): array => [
                'grn_line_id' => $line->id,
                'po_line_id' => $line->po_line_id,
                'sku' => $line->item?->sku,
                'name' => $line->item?->name,
                'purchase_unit' => $line->purchase_unit ?: $line->item?->unit,
                'ordered_quantity' => $line->ordered_quantity,
                'received_quantity' => $line->received_quantity,
                'accepted_quantity' => $line->accepted_quantity,
                'rejected_quantity' => $line->rejected_quantity,
                'unit_cost' => round((float) $line->unit_cost, 2),
                'accepted_amount' => round(((int) $line->accepted_quantity) * ((float) $line->unit_cost), 2),
                'status' => $line->status,
                'discrepancy_type' => $line->discrepancy_type,
            ])->values()->all(),
        ];
    }

    /** @return \Illuminate\Database\Eloquent\Builder<SupplierInvoice> */
    private function findInvoiceByReferenceOrNumber(string $identifier)
    {
        return SupplierInvoice::query()
            ->where(fn ($query) => $query
                ->where('hims_invoice_reference', $identifier)
                ->orWhere('invoice_number', $identifier))
            ->orderByRaw('CASE WHEN hims_invoice_reference = ? THEN 0 ELSE 1 END', [$identifier])
            ->orderBy('id');
    }

    /** @return array<int, string> */
    private function invoiceRelations(): array
    {
        return [
            'purchaseOrder:id,po_number,currency,cost_center_id',
            'purchaseOrder.costCenter:id,code,name,department',
            'supplier:id,name,trade_name',
            'lines.purchaseOrderLine.item:id,sku,name,unit',
        ];
    }

    /** @return array<string, mixed> */
    private function invoicePayload(SupplierInvoice $invoice): array
    {
        return [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'hims_invoice_reference' => $invoice->hims_invoice_reference,
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'total_amount' => round((float) $invoice->total_amount, 2),
            'currency' => $invoice->purchaseOrder?->currency ?: 'PHP',
            'status' => $invoice->status,
            'match_notes' => $invoice->match_notes,
            'submitted_at' => $invoice->submitted_at?->toISOString(),
            'updated_at' => $invoice->updated_at?->toISOString(),
            'po_number' => $invoice->purchaseOrder?->po_number,
            'supplier' => $invoice->supplier ? [
                'id' => $invoice->supplier->id,
                'name' => $invoice->supplier->name,
                'trade_name' => $invoice->supplier->trade_name,
            ] : null,
            'cost_center' => $invoice->purchaseOrder?->costCenter ? [
                'id' => $invoice->purchaseOrder->costCenter->id,
                'code' => $invoice->purchaseOrder->costCenter->code,
                'name' => $invoice->purchaseOrder->costCenter->name,
                'department' => $invoice->purchaseOrder->costCenter->department,
            ] : null,
            'lines' => $invoice->lines->map(fn ($line): array => [
                'po_line_id' => $line->po_line_id,
                'sku' => $line->purchaseOrderLine?->item?->sku,
                'name' => $line->purchaseOrderLine?->item?->name,
                'quantity' => $line->quantity,
                'unit_price' => round((float) $line->unit_price, 2),
                'line_total' => round((float) $line->line_total, 2),
                'match_status' => $line->match_status,
            ])->values()->all(),
            'finance' => $this->financePayload($invoice),
            'payment_status_callback' => [
                'method' => 'PATCH',
                'path' => '/api/v1/integrations/finance/invoices/'.$invoice->invoice_number.'/payment-status',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function validatePaymentStatusUpdate(Request $request): array
    {
        return $request->validate([
            'finance_status' => ['required', 'string', Rule::in(self::FINANCE_STATUSES)],
            'voucher_number' => ['nullable', 'string', 'max:100'],
            'dv_number' => ['nullable', 'string', 'max:100'],
            'gl_reference' => ['nullable', 'string', 'max:100'],
            'ors_burs_number' => ['nullable', 'string', 'max:100'],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'currency' => ['nullable', 'string', 'max:10'],
            'paid_amount' => ['required_if:finance_status,paid', 'nullable', 'numeric', 'min:0.01', 'max:999999999.99'],
            'paid_at' => ['required_if:finance_status,paid', 'nullable', 'date', 'before_or_equal:now'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    /**
     * @param  PurchaseOrder|SupplierInvoice  $model
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>|null
     */
    private function resolveFinanceUpdates(PurchaseOrder|SupplierInvoice $model, array $validated, bool $includeOrsBurs): ?array
    {
        $status = (string) $validated['finance_status'];
        $incomingVoucher = $validated['voucher_number'] ?? $validated['dv_number'] ?? null;
        $voucherNumber = filled($incomingVoucher) ? trim((string) $incomingVoucher) : $model->finance_voucher_number;

        if (in_array($status, ['voucher_created', 'approved_for_payment', 'paid'], true) && blank($voucherNumber)) {
            throw ValidationException::withMessages([
                'voucher_number' => 'A voucher_number (or dv_number) is required when reporting voucher_created, approved_for_payment, or paid.',
            ]);
        }

        $glReference = array_key_exists('gl_reference', $validated) && filled($validated['gl_reference'])
            ? trim((string) $validated['gl_reference'])
            : $model->finance_gl_reference;
        $paymentMethod = array_key_exists('payment_method', $validated) && filled($validated['payment_method'])
            ? strtoupper(trim((string) $validated['payment_method']))
            : $model->finance_payment_method;
        $paymentReference = array_key_exists('payment_reference', $validated) && filled($validated['payment_reference'])
            ? trim((string) $validated['payment_reference'])
            : $model->finance_payment_reference;
        $currency = array_key_exists('currency', $validated) && filled($validated['currency'])
            ? strtoupper(trim((string) $validated['currency']))
            : $model->finance_currency;
        $paidAmount = array_key_exists('paid_amount', $validated) && $validated['paid_amount'] !== null
            ? round((float) $validated['paid_amount'], 2)
            : ($model->finance_paid_amount !== null ? round((float) $model->finance_paid_amount, 2) : null);
        $paidAt = array_key_exists('paid_at', $validated) && filled($validated['paid_at'])
            ? $this->normalizeFinanceTimestamp($validated['paid_at'])
            : $this->normalizeFinanceTimestamp($model->finance_paid_at);
        $notes = array_key_exists('notes', $validated) && filled($validated['notes'])
            ? trim((string) $validated['notes'])
            : $model->finance_notes;

        $candidate = [
            'finance_status' => $status,
            'finance_voucher_number' => $voucherNumber,
            'finance_gl_reference' => $glReference,
            'finance_payment_method' => $paymentMethod,
            'finance_payment_reference' => $paymentReference,
            'finance_currency' => $currency,
            'finance_paid_amount' => $paidAmount,
            'finance_paid_at' => $paidAt,
            'finance_notes' => $notes,
        ];

        $orsUnchanged = true;
        if ($includeOrsBurs && $model instanceof PurchaseOrder && filled($validated['ors_burs_number'] ?? null)) {
            $newOrs = trim((string) $validated['ors_burs_number']);
            $orsUnchanged = $model->ors_burs_number === $newOrs;
            $candidate['ors_burs_number'] = $newOrs;
        }

        $existingPaidAmount = $model->finance_paid_amount !== null ? round((float) $model->finance_paid_amount, 2) : null;
        $existingPaidAt = $this->normalizeFinanceTimestamp($model->finance_paid_at);
        $samePaidAt = $existingPaidAt === null
            ? $paidAt === null
            : $paidAt !== null && $existingPaidAt->equalTo($paidAt);

        $isUnchanged = $orsUnchanged
            && $model->finance_status === $candidate['finance_status']
            && $model->finance_voucher_number === $candidate['finance_voucher_number']
            && $model->finance_gl_reference === $candidate['finance_gl_reference']
            && $model->finance_payment_method === $candidate['finance_payment_method']
            && $model->finance_payment_reference === $candidate['finance_payment_reference']
            && $model->finance_currency === $candidate['finance_currency']
            && $existingPaidAmount === $candidate['finance_paid_amount']
            && $samePaidAt
            && $model->finance_notes === $candidate['finance_notes'];

        if ($isUnchanged) {
            return null;
        }

        $candidate['finance_last_synced_at'] = now()->startOfSecond();

        return $candidate;
    }

    private function normalizeFinanceTimestamp(mixed $value): ?Carbon
    {
        if ($value === null || blank($value)) {
            return null;
        }

        return Carbon::parse($value)
            ->timezone(config('app.timezone'))
            ->startOfSecond();
    }

    /** @return array<string, mixed> */
    private function financePayload(PurchaseOrder|SupplierInvoice $model): array
    {
        return [
            'status' => $model->finance_status,
            'dv_number' => $model->finance_voucher_number,
            'voucher_number' => $model->finance_voucher_number,
            'gl_reference' => $model->finance_gl_reference,
            'payment_method' => $model->finance_payment_method,
            'payment_reference' => $model->finance_payment_reference,
            'currency' => $model->finance_currency,
            'paid_amount' => $model->finance_paid_amount !== null ? round((float) $model->finance_paid_amount, 2) : null,
            'paid_at' => $model->finance_paid_at?->toISOString(),
            'last_synced_at' => $model->finance_last_synced_at?->toISOString(),
            'notes' => $model->finance_notes,
        ];
    }

    /** @return array<string, mixed> */
    private function financeAuditSnapshot(PurchaseOrder|SupplierInvoice $model): array
    {
        return [
            'finance_status' => $model->finance_status,
            'finance_voucher_number' => $model->finance_voucher_number,
            'finance_gl_reference' => $model->finance_gl_reference,
            'finance_payment_method' => $model->finance_payment_method,
            'finance_payment_reference' => $model->finance_payment_reference,
            'finance_currency' => $model->finance_currency,
            'finance_paid_amount' => $model->finance_paid_amount !== null ? round((float) $model->finance_paid_amount, 2) : null,
            'finance_paid_at' => $model->finance_paid_at?->toISOString(),
        ];
    }
}
