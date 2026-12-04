<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\PurchaseOrderStatus;
use App\Models\AuditLog;
use App\Models\CostCenter;
use App\Models\CostCenterBudget;
use App\Models\GoodsReceiptNote;
use App\Models\GoodsReceiptNoteLine;
use App\Models\InspectionAcceptanceReport;
use App\Models\InventoryItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceLine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceIntegrationApiTest extends TestCase
{
    use RefreshDatabase;

    private const FINANCE_KEY = 'synthetic-finance-integration-key-for-tests';

    private const FLEET_KEY = 'synthetic-fleet-integration-key-for-tests';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.finance.api_key_sha256', hash('sha256', self::FINANCE_KEY));
        config()->set('services.fleet.api_key_sha256', hash('sha256', self::FLEET_KEY));
    }

    public function test_finance_endpoints_enforce_dedicated_api_key_and_fail_closed(): void
    {
        $this->getJson('/api/v1/integrations/finance/commitments')->assertUnauthorized();

        $this->withHeader('X-API-Key', 'wrong-synthetic-key')
            ->getJson('/api/v1/integrations/finance/commitments')
            ->assertUnauthorized();

        // Fleet key must never authenticate against Finance endpoints.
        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson('/api/v1/integrations/finance/commitments')
            ->assertUnauthorized();

        config()->set('services.finance.api_key_sha256', '');

        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/finance/commitments')
            ->assertServiceUnavailable();
    }

    public function test_finance_can_poll_commitments_receipts_invoices_and_budgets(): void
    {
        $fixture = $this->seedFinanceFixture();

        // 1. Commitments: excludes draft POs, exposes GL code and cost center, hides supplier tax_number.
        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/finance/commitments?cost_center_code=CC-FIN-01')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.po_number', 'PO-FIN-001')
            ->assertJsonPath('data.0.pr_number', 'PR-FIN-001')
            ->assertJsonPath('data.0.status', PurchaseOrderStatus::Approved->value)
            ->assertJsonPath('data.0.cost_center.code', 'CC-FIN-01')
            ->assertJsonPath('data.0.total_amount', 2500)
            ->assertJsonPath('data.0.total_encumbered_amount', 2500)
            ->assertJsonPath('data.0.lines.0.sku', 'FIN-ITEM-001')
            ->assertJsonPath('data.0.lines.0.gl_account_code', '50203070')
            ->assertJsonMissingPath('data.0.supplier.tax_number');

        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/finance/commitments/PO-FIN-001')
            ->assertOk()
            ->assertJsonPath('data.po_number', 'PO-FIN-001')
            ->assertJsonPath('data.ors_burs_number', 'ORS-2026-001');

        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/finance/commitments/PO-FIN-DRAFT')
            ->assertNotFound();

        // 2. Receipts + IAR: excludes draft GRNs, returns accepted quantities and liquidated damages.
        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/finance/receipts?po_number=PO-FIN-001')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.grn_number', 'GRN-FIN-001')
            ->assertJsonPath('data.0.po_number', 'PO-FIN-001')
            ->assertJsonPath('data.0.iar.iar_number', 'IAR-FIN-001')
            ->assertJsonPath('data.0.iar.liquidated_damages_amount', 125.5)
            ->assertJsonPath('data.0.lines.0.accepted_quantity', 10)
            ->assertJsonPath('data.0.lines.0.accepted_amount', 2500);

        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/finance/receipts/GRN-FIN-DRAFT')
            ->assertNotFound();

        // 3. Supplier Invoices: returns 3-way match evidence.
        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/finance/invoices?po_number=PO-FIN-001&status=matched')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.invoice_number', 'INV-FIN-001')
            ->assertJsonPath('data.0.hims_invoice_reference', 'HIMS-INV-PO-FIN-001-01')
            ->assertJsonPath('data.0.total_amount', 2500)
            ->assertJsonPath('data.0.lines.0.match_status', 'matched')
            ->assertJsonPath('data.0.lines.0.line_total', 2500);

        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/finance/invoices/INV-FIN-001')
            ->assertOk()
            ->assertJsonPath('data.invoice_number', 'INV-FIN-001')
            ->assertJsonPath('data.hims_invoice_reference', 'HIMS-INV-PO-FIN-001-01');

        // 4. Cost-Center Budgets: returns allocated/encumbered/spent/available summary.
        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/finance/budgets?fiscal_year=2026&cost_center_code=CC-FIN-01')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.fiscal_year', 2026)
            ->assertJsonPath('data.0.cost_center.code', 'CC-FIN-01')
            ->assertJsonPath('data.0.allocated_budget', 100000)
            ->assertJsonPath('data.0.hard_encumbered', 2500)
            ->assertJsonPath('data.0.spent_amount', 10000)
            ->assertJsonPath('data.0.available_budget', 87500);

        // 5. Validation errors return 422.
        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/finance/commitments?status=draft')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertNotNull($fixture['po']->id);
    }

    public function test_finance_can_report_voucher_and_paid_status_on_commitments_and_invoices_idempotently(): void
    {
        $fixture = $this->seedFinanceFixture();
        $po = $fixture['po'];
        $invoice = $fixture['invoice'];

        // 1. Validation: missing voucher_number on voucher_created and missing paid fields on paid -> 422.
        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->patchJson('/api/v1/integrations/finance/commitments/PO-FIN-001/payment-status', [
                'finance_status' => 'voucher_created',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('voucher_number');

        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->patchJson('/api/v1/integrations/finance/commitments/PO-FIN-001/payment-status', [
                'finance_status' => 'paid',
                'dv_number' => 'DV-2026-0001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['paid_amount', 'paid_at']);

        // Draft PO cannot receive payment callbacks.
        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->patchJson('/api/v1/integrations/finance/commitments/PO-FIN-DRAFT/payment-status', [
                'finance_status' => 'pending_ap',
            ])
            ->assertNotFound();

        // Fleet key rejected on Phase 2 PATCH.
        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->patchJson('/api/v1/integrations/finance/commitments/PO-FIN-001/payment-status', [
                'finance_status' => 'pending_ap',
            ])
            ->assertUnauthorized();

        // 2. Report voucher_created using dv_number alias.
        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->patchJson('/api/v1/integrations/finance/commitments/PO-FIN-001/payment-status', [
                'finance_status' => 'voucher_created',
                'dv_number' => 'DV-2026-0001',
                'gl_reference' => 'GL-JEV-2026-88',
                'notes' => 'Disbursement voucher prepared.',
            ])
            ->assertOk()
            ->assertJsonPath('unchanged', false)
            ->assertJsonPath('data.status', PurchaseOrderStatus::Approved->value)
            ->assertJsonPath('data.finance.status', 'voucher_created')
            ->assertJsonPath('data.finance.voucher_number', 'DV-2026-0001')
            ->assertJsonPath('data.finance.gl_reference', 'GL-JEV-2026-88');

        // 3. Duplicate retry is idempotent (unchanged: true, no duplicate audit log).
        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->patchJson('/api/v1/integrations/finance/commitments/PO-FIN-001/payment-status', [
                'finance_status' => 'voucher_created',
                'dv_number' => 'DV-2026-0001',
                'gl_reference' => 'GL-JEV-2026-88',
                'notes' => 'Disbursement voucher prepared.',
            ])
            ->assertOk()
            ->assertJsonPath('unchanged', true);

        $this->assertSame(
            1,
            AuditLog::where('action', AuditAction::UpdatedFinancePaymentStatus->value)
                ->where('target_id', $po->id)
                ->count()
        );

        // 4. Report paid via invoice endpoint using string 4-decimal paid_amount, currency, and payment_method.
        $this->travelTo(now()->startOfSecond());
        $paidAt = now('UTC')->subMinutes(5)->startOfSecond()->toISOString();
        $expectedSyncedAt = now('UTC')->toISOString();
        $paidResponse = $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->patchJson('/api/v1/integrations/finance/invoices/INV-FIN-001/payment-status', [
                'finance_status' => 'paid',
                'dv_number' => 'DV-2026-0001',
                'payment_method' => 'eft',
                'payment_reference' => 'LDDAP-ADA-2026-042',
                'currency' => 'PHP',
                'paid_amount' => '2500.0000',
                'paid_at' => $paidAt,
                'notes' => 'Settled via LDDAP-ADA.',
            ])
            ->assertOk()
            ->assertJsonPath('unchanged', false)
            ->assertJsonPath('data.finance.status', 'paid')
            ->assertJsonPath('data.finance.dv_number', 'DV-2026-0001')
            ->assertJsonPath('data.finance.voucher_number', 'DV-2026-0001')
            ->assertJsonPath('data.finance.payment_method', 'EFT')
            ->assertJsonPath('data.finance.payment_reference', 'LDDAP-ADA-2026-042')
            ->assertJsonPath('data.finance.currency', 'PHP')
            ->assertJsonPath('data.finance.paid_amount', 2500)
            ->assertJsonPath('data.finance.paid_at', $paidAt)
            ->assertJsonPath('data.finance.last_synced_at', $expectedSyncedAt)
            ->assertJsonPath('data.updated_at', $expectedSyncedAt);

        $paidUpdatedAt = $paidResponse->json('data.updated_at');
        $paidLastSyncedAt = $paidResponse->json('data.finance.last_synced_at');

        $this->assertSame('paid', $invoice->fresh()->finance_status);
        $this->assertSame('EFT', $invoice->fresh()->finance_payment_method);
        $this->assertSame('PHP', $invoice->fresh()->finance_currency);
        $this->assertSame('paid', $po->fresh()->finance_status);
        $this->assertSame('EFT', $po->fresh()->finance_payment_method);
        $this->assertSame('LDDAP-ADA-2026-042', $po->fresh()->finance_payment_reference);
        $this->assertSame(PurchaseOrderStatus::Approved->value, $po->fresh()->status);

        // Idempotent retry on invoice endpoint.
        $this->travel(2)->seconds();

        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->patchJson('/api/v1/integrations/finance/invoices/INV-FIN-001/payment-status', [
                'finance_status' => 'paid',
                'dv_number' => 'DV-2026-0001',
                'payment_method' => 'eft',
                'payment_reference' => 'LDDAP-ADA-2026-042',
                'currency' => 'PHP',
                'paid_amount' => '2500.0000',
                'paid_at' => $paidAt,
                'notes' => 'Settled via LDDAP-ADA.',
            ])
            ->assertOk()
            ->assertJsonPath('unchanged', true)
            ->assertJsonPath('data.updated_at', $paidUpdatedAt)
            ->assertJsonPath('data.finance.last_synced_at', $paidLastSyncedAt)
            ->assertJsonPath('data.finance.paid_at', $paidAt);

        $this->assertSame(
            1,
            AuditLog::where('action', AuditAction::UpdatedFinancePaymentStatus->value)
                ->where('target_type', $invoice->getMorphClass())
                ->where('target_id', $invoice->id)
                ->count()
        );

        // Verify Purchases UI displays Finance payment badge and DV/payment reference.
        $this->withoutVite();
        $manager = User::factory()->inventoryManager()->create();
        $this->actingAs($manager)
            ->get(route('inventory.purchases'))
            ->assertOk()
            ->assertSee('Finance: Paid')
            ->assertSee('DV-2026-0001')
            ->assertSee('EFT LDDAP-ADA-2026-042');
    }

    /** @return array<string, mixed> */
    private function seedFinanceFixture(): array
    {
        $user = User::factory()->inventoryManager()->create();
        $costCenter = CostCenter::create([
            'code' => 'CC-FIN-01',
            'name' => 'Synthetic Finance Cost Center',
            'department' => 'Pharmacy',
            'is_active' => true,
        ]);
        CostCenterBudget::create([
            'cost_center_id' => $costCenter->id,
            'fiscal_year' => 2026,
            'allocated_budget' => 100000.00,
            'soft_encumbered' => 0.00,
            'hard_encumbered' => 2500.00,
            'spent_amount' => 10000.00,
            'currency' => 'PHP',
        ]);
        $supplier = Supplier::create([
            'name' => 'Synthetic Finance Supplier',
            'trade_name' => 'SynFin Med',
            'tax_number' => 'TIN-000-000-000',
            'status' => 'active',
            'accreditation_status' => 'approved',
        ]);
        $item = InventoryItem::create([
            'sku' => 'FIN-ITEM-001',
            'name' => 'Synthetic Sterile Gloves',
            'unit' => 'box',
            'status' => 'active',
        ]);
        $pr = PurchaseRequest::create([
            'pr_number' => 'PR-FIN-001',
            'title' => 'Synthetic Finance Purchase Request',
            'requester_id' => $user->id,
            'department' => 'Pharmacy',
            'cost_center_id' => $costCenter->id,
            'status' => 'approved',
            'total_estimated_amount' => 2500.00,
            'currency' => 'PHP',
        ]);
        $prLine = PurchaseRequestLine::create([
            'purchase_request_id' => $pr->id,
            'item_id' => $item->id,
            'line_number' => 1,
            'gl_account_code' => '50203070',
            'item_description' => 'Synthetic Sterile Gloves',
            'quantity' => 10,
            'uom' => 'box',
            'estimated_unit_price' => 250.00,
            'estimated_total_price' => 2500.00,
        ]);

        $po = PurchaseOrder::create([
            'po_number' => 'PO-FIN-001',
            'supplier_id' => $supplier->id,
            'purchase_request_id' => $pr->id,
            'cost_center_id' => $costCenter->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'unit_cost' => 250.00,
            'total_amount' => 2500.00,
            'total_encumbered_amount' => 2500.00,
            'currency' => 'PHP',
            'ors_burs_number' => 'ORS-2026-001',
            'fund_cluster' => '01-Regular Agency Fund',
            'status' => PurchaseOrderStatus::Approved->value,
            'requested_at' => now(),
        ]);
        $poLine = PurchaseOrderLine::create([
            'purchase_order_id' => $po->id,
            'pr_line_id' => $prLine->id,
            'item_id' => $item->id,
            'line_number' => 1,
            'purchase_unit' => 'box',
            'ordered_quantity' => 10,
            'received_quantity' => 10,
            'accepted_quantity' => 10,
            'rejected_quantity' => 0,
            'invoiced_quantity' => 10,
            'unit_price' => 250.00,
            'total_line_amount' => 2500.00,
            'line_status' => 'fulfilled',
        ]);

        PurchaseOrder::create([
            'po_number' => 'PO-FIN-DRAFT',
            'supplier_id' => $supplier->id,
            'cost_center_id' => $costCenter->id,
            'item_id' => $item->id,
            'quantity' => 2,
            'unit_cost' => 100.00,
            'total_amount' => 200.00,
            'status' => PurchaseOrderStatus::Draft->value,
            'requested_at' => now(),
        ]);

        $grn = GoodsReceiptNote::create([
            'grn_number' => 'GRN-FIN-001',
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'dr_number' => 'DR-FIN-001',
            'sales_invoice_number' => 'INV-FIN-001',
            'received_by_id' => $user->id,
            'receipt_status' => 'posted',
            'delivery_status' => 'complete',
            'received_at' => now(),
        ]);
        GoodsReceiptNoteLine::create([
            'goods_receipt_note_id' => $grn->id,
            'po_line_id' => $poLine->id,
            'item_id' => $item->id,
            'purchase_unit' => 'box',
            'ordered_quantity' => 10,
            'received_quantity' => 10,
            'accepted_quantity' => 10,
            'rejected_quantity' => 0,
            'unit_cost' => 250.00,
            'status' => 'accepted',
        ]);
        InspectionAcceptanceReport::create([
            'iar_number' => 'IAR-FIN-001',
            'goods_receipt_note_id' => $grn->id,
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'invoice_number' => 'INV-FIN-001',
            'iar_date' => today()->toDateString(),
            'inspection_date' => today()->toDateString(),
            'acceptance_date' => today()->toDateString(),
            'inspection_status' => 'in_order',
            'status' => 'accepted',
            'days_delayed' => 2,
            'liquidated_damages_amount' => 125.50,
        ]);

        GoodsReceiptNote::create([
            'grn_number' => 'GRN-FIN-DRAFT',
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'received_by_id' => $user->id,
            'receipt_status' => 'draft',
            'received_at' => now(),
        ]);

        $invoice = SupplierInvoice::create([
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $po->id,
            'invoice_number' => 'INV-FIN-001',
            'hims_invoice_reference' => 'HIMS-INV-PO-FIN-001-01',
            'invoice_date' => today()->toDateString(),
            'total_amount' => 2500.00,
            'status' => 'matched',
            'submitted_by' => $user->id,
            'submitted_at' => now(),
        ]);
        SupplierInvoiceLine::create([
            'supplier_invoice_id' => $invoice->id,
            'po_line_id' => $poLine->id,
            'quantity' => 10,
            'unit_price' => 250.00,
            'line_total' => 2500.00,
            'match_status' => 'matched',
        ]);

        return compact('po', 'grn', 'invoice');
    }
}
