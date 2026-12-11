<?php

namespace App\Http\Controllers\Inventory;

use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\CostCenter;
use App\Models\CostCenterBudget;
use App\Models\PurchaseOrderLine;
use App\Models\SupplierInvoice;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class FinanceWorkspaceController extends Controller implements HasMiddleware
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<int, Middleware|string>
     */
    public static function middleware(): array
    {
        return [
            'auth:web,admin,super_admin',
            new Middleware('can:'.Permission::ViewProcurementSensitiveData->value, only: ['invoices', 'budgets']),
            new Middleware('can:'.Permission::ApprovePurchaseOrder->value, only: ['reviewInvoice']),
            new Middleware('can:'.Permission::ManageProcurement->value, only: ['saveBudget']),
        ];
    }

    public function invoices(Request $request): View
    {
        $statusOptions = [
            'matched' => 'Matched',
            'exception' => 'Exception',
            'approved' => 'Approved',
            'disputed' => 'Disputed',
        ];
        $financeStatusOptions = [
            'unreported' => 'Awaiting Finance Sync',
            'pending_ap' => 'Pending AP',
            'voucher_created' => 'Voucher Created',
            'approved_for_payment' => 'Approved for Payment',
            'paid' => 'Paid',
            'on_hold' => 'On Hold',
            'reversed' => 'Reversed',
        ];

        $selectedStatus = array_key_exists((string) $request->query('status'), $statusOptions)
            ? (string) $request->query('status')
            : null;
        $selectedFinanceStatus = array_key_exists((string) $request->query('finance_status'), $financeStatusOptions)
            ? (string) $request->query('finance_status')
            : null;
        $search = trim((string) $request->query('search', ''));

        $invoices = SupplierInvoice::query()
            ->with([
                'supplier:id,name',
                'purchaseOrder:id,po_number,currency,cost_center_id,status',
                'purchaseOrder.costCenter:id,code,name',
                'lines.purchaseOrderLine.item:id,name,sku,unit',
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(fn ($sub) => $sub
                    ->where('hims_invoice_reference', 'like', $term)
                    ->orWhere('invoice_number', 'like', $term)
                    ->orWhere('finance_voucher_number', 'like', $term)
                    ->orWhereHas('purchaseOrder', fn ($po) => $po->where('po_number', 'like', $term))
                    ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'like', $term)));
            })
            ->when($selectedStatus !== null, fn ($query) => $query->where('status', $selectedStatus))
            ->when($selectedFinanceStatus !== null, function ($query) use ($selectedFinanceStatus): void {
                if ($selectedFinanceStatus === 'unreported') {
                    $query->whereNull('finance_status');
                } else {
                    $query->where('finance_status', $selectedFinanceStatus);
                }
            })
            ->latest('submitted_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        $summaryRow = SupplierInvoice::query()
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw("SUM(CASE WHEN status IN ('matched', 'approved') THEN 1 ELSE 0 END) as ready_count")
            ->selectRaw("SUM(CASE WHEN status IN ('exception', 'disputed') THEN 1 ELSE 0 END) as exception_count")
            ->selectRaw("SUM(CASE WHEN finance_status = 'paid' THEN 1 ELSE 0 END) as paid_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN finance_status = 'paid' THEN COALESCE(finance_paid_amount, total_amount) ELSE 0 END), 0) as paid_total")
            ->first();

        return view('inventory.finance.invoices', [
            'invoices' => $invoices,
            'statusOptions' => $statusOptions,
            'financeStatusOptions' => $financeStatusOptions,
            'filters' => [
                'search' => $search,
                'status' => $selectedStatus,
                'finance_status' => $selectedFinanceStatus,
            ],
            'summary' => [
                'total' => (int) ($summaryRow->total_count ?? 0),
                'ready' => (int) ($summaryRow->ready_count ?? 0),
                'exceptions' => (int) ($summaryRow->exception_count ?? 0),
                'paid_count' => (int) ($summaryRow->paid_count ?? 0),
                'paid_total' => round((float) ($summaryRow->paid_total ?? 0), 2),
            ],
        ]);
    }

    public function reviewInvoice(Request $request, SupplierInvoice $invoice): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'string', Rule::in(['approve', 'dispute'])],
            'review_notes' => ['required_if:decision,dispute', 'nullable', 'string', 'max:500'],
        ], [
            'review_notes.required_if' => 'Provide a dispute reason before marking an invoice as disputed.',
        ]);

        $decision = (string) $validated['decision'];
        $notes = trim((string) ($validated['review_notes'] ?? ''));

        DB::transaction(function () use ($request, $invoice, $decision, $notes): void {
            $lockedInvoice = SupplierInvoice::query()
                ->with('lines')
                ->lockForUpdate()
                ->findOrFail($invoice->id);

            if ($lockedInvoice->finance_status === 'paid') {
                throw ValidationException::withMessages([
                    'decision' => 'Invoices already marked paid by Finance cannot be modified.',
                ]);
            }

            $oldStatus = (string) $lockedInvoice->status;
            $oldNotes = $lockedInvoice->match_notes;
            $wasCountedAsInvoiced = in_array($oldStatus, ['matched', 'approved'], true);
            $newStatus = $decision === 'approve' ? 'approved' : 'disputed';

            if ($decision === 'approve' && ! $wasCountedAsInvoiced) {
                foreach ($lockedInvoice->lines as $line) {
                    $poLine = PurchaseOrderLine::query()->lockForUpdate()->find($line->po_line_id);
                    if (! $poLine) {
                        continue;
                    }
                    $remaining = max(0, (int) $poLine->accepted_quantity - (int) $poLine->invoiced_quantity);
                    if ((int) $line->quantity > $remaining) {
                        throw ValidationException::withMessages([
                            'decision' => "Cannot approve invoice: line quantity ({$line->quantity}) exceeds remaining un-invoiced accepted quantity ({$remaining}).",
                        ]);
                    }
                    $poLine->increment('invoiced_quantity', (int) $line->quantity);
                }
            } elseif ($decision === 'dispute' && $wasCountedAsInvoiced) {
                foreach ($lockedInvoice->lines as $line) {
                    $poLine = PurchaseOrderLine::query()->lockForUpdate()->find($line->po_line_id);
                    if ($poLine) {
                        $poLine->update([
                            'invoiced_quantity' => max(0, (int) $poLine->invoiced_quantity - (int) $line->quantity),
                        ]);
                    }
                }
            }

            $reviewerName = $request->user()->name;
            $formattedNote = $notes !== ''
                ? ($decision === 'approve' ? "Approved by {$reviewerName}: {$notes}" : "Disputed by {$reviewerName}: {$notes}")
                : "Approved by {$reviewerName} after 3-way match review.";

            $lockedInvoice->update([
                'status' => $newStatus,
                'match_notes' => $formattedNote,
            ]);

            $this->audit->log(
                AuditAction::ReviewedSupplierInvoice,
                $request->user(),
                "Marked supplier invoice {$lockedInvoice->invoice_number} ({$lockedInvoice->hims_invoice_reference}) as {$newStatus}.",
                $lockedInvoice,
                $lockedInvoice->hims_invoice_reference ?: $lockedInvoice->invoice_number,
                oldValues: [
                    'status' => $oldStatus,
                    'match_notes' => $oldNotes,
                ],
                newValues: [
                    'status' => $newStatus,
                    'match_notes' => $formattedNote,
                ],
            );
        });

        $label = $decision === 'approve' ? 'approved for Accounts Payable' : 'marked as disputed';

        return back()->with('success', "Invoice {$invoice->invoice_number} {$label}.");
    }

    public function budgets(Request $request): View
    {
        $currentYear = (int) date('Y');
        $fiscalYear = (int) $request->query('fiscal_year', $currentYear);
        if ($fiscalYear < 2020 || $fiscalYear > 2100) {
            $fiscalYear = $currentYear;
        }

        $availableYears = CostCenterBudget::query()
            ->select('fiscal_year')
            ->distinct()
            ->pluck('fiscal_year')
            ->map(fn ($year): int => (int) $year)
            ->merge([$currentYear - 1, $currentYear, $currentYear + 1, $fiscalYear])
            ->unique()
            ->sort()
            ->values()
            ->all();

        $costCenters = CostCenter::query()
            ->where('is_active', true)
            ->with(['budgets' => fn ($query) => $query->where('fiscal_year', $fiscalYear)])
            ->orderBy('name')
            ->get();

        $rows = $costCenters->map(function (CostCenter $center) use ($fiscalYear): array {
            /** @var CostCenterBudget|null $budget */
            $budget = $center->budgets->first();
            $allocated = $budget ? round((float) $budget->allocated_budget, 2) : null;
            $soft = $budget ? round((float) $budget->soft_encumbered, 2) : 0.0;
            $hard = $budget ? round((float) $budget->hard_encumbered, 2) : 0.0;
            $spent = $budget ? round((float) $budget->spent_amount, 2) : 0.0;
            $available = $budget ? round($budget->availableBudget(), 2) : 0.0;
            $utilization = $budget ? $budget->utilizationPercentage() : 0.0;

            return [
                'cost_center' => $center,
                'budget' => $budget,
                'fiscal_year' => $fiscalYear,
                'allocated' => $allocated,
                'soft_encumbered' => $soft,
                'hard_encumbered' => $hard,
                'spent' => $spent,
                'committed_floor' => round($soft + $hard + $spent, 2),
                'available' => $available,
                'utilization' => $utilization,
            ];
        });

        $summary = [
            'allocated' => round($rows->sum(fn (array $row): float => (float) ($row['allocated'] ?? 0)), 2),
            'encumbered' => round($rows->sum(fn (array $row): float => $row['soft_encumbered'] + $row['hard_encumbered']), 2),
            'spent' => round($rows->sum('spent'), 2),
            'available' => round($rows->sum('available'), 2),
            'unconfigured_count' => $rows->whereNull('allocated')->count(),
        ];

        return view('inventory.finance.budgets', [
            'fiscalYear' => $fiscalYear,
            'availableYears' => $availableYears,
            'rows' => $rows,
            'summary' => $summary,
        ]);
    }

    public function saveBudget(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'cost_center_id' => ['required', 'integer', Rule::exists('cost_centers', 'id')->where('is_active', true)],
            'fiscal_year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'allocated_budget' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
        ]);

        $costCenter = CostCenter::query()->findOrFail((int) $validated['cost_center_id']);
        $fiscalYear = (int) $validated['fiscal_year'];
        $allocatedBudget = round((float) $validated['allocated_budget'], 2);

        DB::transaction(function () use ($request, $costCenter, $fiscalYear, $allocatedBudget): void {
            $budget = CostCenterBudget::query()
                ->where('cost_center_id', $costCenter->id)
                ->where('fiscal_year', $fiscalYear)
                ->lockForUpdate()
                ->first();

            $committedFloor = $budget
                ? round((float) $budget->soft_encumbered + (float) $budget->hard_encumbered + (float) $budget->spent_amount, 2)
                : 0.0;

            if ($allocatedBudget < $committedFloor) {
                throw ValidationException::withMessages([
                    'allocated_budget' => 'Allocated budget cannot be lower than already encumbered and spent funds (PHP '.number_format($committedFloor, 2).').',
                ]);
            }

            $oldValues = $budget ? [
                'fiscal_year' => (int) $budget->fiscal_year,
                'allocated_budget' => round((float) $budget->allocated_budget, 2),
            ] : [];

            if ($budget) {
                $budget->update(['allocated_budget' => $allocatedBudget]);
            } else {
                $budget = CostCenterBudget::create([
                    'cost_center_id' => $costCenter->id,
                    'fiscal_year' => $fiscalYear,
                    'allocated_budget' => $allocatedBudget,
                    'soft_encumbered' => 0,
                    'hard_encumbered' => 0,
                    'spent_amount' => 0,
                    'currency' => 'PHP',
                ]);
            }

            $this->audit->log(
                AuditAction::SavedCostCenterBudget,
                $request->user(),
                "Saved FY {$fiscalYear} budget for {$costCenter->name} ({$costCenter->code}) at PHP ".number_format($allocatedBudget, 2).'.',
                $budget,
                "{$costCenter->code} (FY {$fiscalYear})",
                oldValues: $oldValues,
                newValues: [
                    'fiscal_year' => $fiscalYear,
                    'allocated_budget' => $allocatedBudget,
                    'currency' => $budget->currency ?: 'PHP',
                ],
            );
        });

        return redirect()
            ->route('inventory.finance.budgets', ['fiscal_year' => $fiscalYear])
            ->with('success', "FY {$fiscalYear} budget saved for {$costCenter->name}.");
    }
}
