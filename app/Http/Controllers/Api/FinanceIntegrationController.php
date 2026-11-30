<?php

namespace App\Http\Controllers\Api;

use App\Enums\PurchaseOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\CostCenterBudget;
use App\Models\GoodsReceiptNote;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class FinanceIntegrationController extends Controller
{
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
        $invoice = SupplierInvoice::query()
            ->where('invoice_number', $invoiceNumber)
            ->with($this->invoiceRelations())
            ->firstOrFail();

        return response()->json(['data' => $this->invoicePayload($invoice)]);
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
        ];
    }
}
