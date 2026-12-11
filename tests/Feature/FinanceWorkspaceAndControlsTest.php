<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\CostCenter;
use App\Models\CostCenterBudget;
use App\Models\InventoryItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceWorkspaceAndControlsTest extends TestCase
{
    use RefreshDatabase;

    private const FINANCE_API_KEY = 'finance-test-secret-key-2026';

    public function test_finance_reviewer_has_financial_visibility_and_can_review_invoices_while_auditor_is_read_only(): void
    {
        $financeReviewer = User::factory()->role(UserRole::FinanceReviewer)->create();
        $auditor = User::factory()->role(UserRole::Auditor)->create();
        $viewer = User::factory()->create();

        $this->assertTrue($financeReviewer->can(Permission::ViewProcurementSensitiveData->value));
        $this->assertTrue($financeReviewer->can(Permission::ApprovePurchaseOrder->value));
        $this->assertFalse($financeReviewer->can(Permission::IssuePurchaseOrder->value));

        $this->actingAs($financeReviewer)->get(route('inventory.finance.invoices'))->assertOk();
        $this->actingAs($financeReviewer)->get(route('inventory.finance.budgets'))->assertOk();

        $this->actingAs($auditor)->get(route('inventory.finance.invoices'))->assertOk();
        $this->actingAs($auditor)->get(route('inventory.finance.budgets'))->assertOk();

        $this->actingAs($viewer)->get(route('inventory.finance.invoices'))->assertForbidden();
        $this->actingAs($viewer)->get(route('inventory.finance.budgets'))->assertForbidden();

        $costCenter = CostCenter::create([
            'code' => 'CC-FIN-01',
            'name' => 'Pharmacy Operations',
            'department' => 'Pharmacy',
            'is_active' => true,
        ]);

        // Auditor and FinanceReviewer cannot mutate budgets (requires ManageProcurement)
        $this->actingAs($auditor)
            ->post(route('inventory.finance.budgets.save'), [
                'cost_center_id' => $costCenter->id,
                'fiscal_year' => 2027,
                'allocated_budget' => 500000,
            ])
            ->assertForbidden();

        $this->actingAs($financeReviewer)
            ->post(route('inventory.finance.budgets.save'), [
                'cost_center_id' => $costCenter->id,
                'fiscal_year' => 2027,
                'allocated_budget' => 500000,
            ])
            ->assertForbidden();
    }

    public function test_supplier_invoicing_tracks_invoiced_quantity_blocks_double_billing_and_supports_hims_reference_callback(): void
    {
        config()->set('services.finance.api_key_sha256', hash('sha256', self::FINANCE_API_KEY));

        $supplier = Supplier::create([
            'name' => 'MedCore Pharma Supply',
            'status' => 'active',
        ]);
        $vendorFinance = User::factory()->role(UserRole::VendorFinance)->create([
            'supplier_id' => $supplier->id,
        ]);
        $financeReviewer = User::factory()->role(UserRole::FinanceReviewer)->create();
        $auditor = User::factory()->role(UserRole::Auditor)->create();

        $item = InventoryItem::create([
            'name' => 'Cefuroxime 750mg Vial',
            'sku' => 'MED-CEFU-750',
            'unit' => 'vial',
            'quantity_on_hand' => 10,
            'reorder_level' => 5,
            'unit_cost' => 120.00,
            'status' => 'active',
        ]);

        $po = PurchaseOrder::create([
            'po_number' => 'PO-FIN-2026-001',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'unit_cost' => 120.00,
            'total_amount' => 1200.00,
            'currency' => 'PHP',
            'status' => PurchaseOrderStatus::Received->value,
        ]);

        $poLine = PurchaseOrderLine::create([
            'purchase_order_id' => $po->id,
            'item_id' => $item->id,
            'line_number' => 1,
            'ordered_quantity' => 10,
            'received_quantity' => 10,
            'accepted_quantity' => 10,
            'invoiced_quantity' => 0,
            'unit_price' => 120.00,
            'total_line_amount' => 1200.00,
            'line_status' => 'received',
        ]);

        // 1. First invoice matches full accepted quantity and increments invoiced_quantity
        $this->actingAs($vendorFinance)
            ->post(route('supplier.invoices.store'), [
                'purchase_order_id' => $po->id,
                'invoice_number' => 'SI-0001',
                'invoice_date' => today()->toDateString(),
                'lines' => [[
                    'po_line_id' => $poLine->id,
                    'quantity' => 10,
                    'unit_price' => 120.00,
                ]],
            ])
            ->assertRedirect();

        $firstInvoice = SupplierInvoice::where('invoice_number', 'SI-0001')->firstOrFail();
        $this->assertSame('matched', $firstInvoice->status);
        $this->assertSame(10, $poLine->fresh()->invoiced_quantity);

        // 2. Duplicate second invoice for same accepted quantity is flagged as exception and does NOT double-increment invoiced_quantity
        $this->actingAs($vendorFinance)
            ->post(route('supplier.invoices.store'), [
                'purchase_order_id' => $po->id,
                'invoice_number' => 'SI-0002',
                'invoice_date' => today()->toDateString(),
                'lines' => [[
                    'po_line_id' => $poLine->id,
                    'quantity' => 10,
                    'unit_price' => 120.00,
                ]],
            ])
            ->assertRedirect();

        $secondInvoice = SupplierInvoice::where('invoice_number', 'SI-0002')->firstOrFail();
        $this->assertSame('exception', $secondInvoice->status);
        $this->assertSame(10, $poLine->fresh()->invoiced_quantity);

        // 3. Auditor cannot review invoice
        $this->actingAs($auditor)
            ->post(route('inventory.finance.invoices.review', $firstInvoice), [
                'decision' => 'dispute',
                'review_notes' => 'Auditor should be blocked',
            ])
            ->assertForbidden();

        // 4. Finance Reviewer disputes first invoice -> releases invoiced_quantity back to 0 and logs audit trail
        $this->actingAs($financeReviewer)
            ->post(route('inventory.finance.invoices.review', $firstInvoice), [
                'decision' => 'dispute',
                'review_notes' => 'Superseded by corrected SI-0002',
            ])
            ->assertRedirect();

        $this->assertSame('disputed', $firstInvoice->fresh()->status);
        $this->assertSame(0, $poLine->fresh()->invoiced_quantity);
        $this->assertTrue(AuditLog::where('action', AuditAction::ReviewedSupplierInvoice->value)->exists());

        // 5. Finance Reviewer approves second invoice -> re-claims invoiced_quantity = 10
        $this->actingAs($financeReviewer)
            ->post(route('inventory.finance.invoices.review', $secondInvoice), [
                'decision' => 'approve',
                'review_notes' => 'Verified corrected official receipt',
            ])
            ->assertRedirect();

        $this->assertSame('approved', $secondInvoice->fresh()->status);
        $this->assertSame(10, $poLine->fresh()->invoiced_quantity);

        // 6. External Finance API accepts globally unique hims_invoice_reference for GET and PATCH callbacks
        $this->withHeaders(['X-API-Key' => self::FINANCE_API_KEY])
            ->getJson('/api/v1/integrations/finance/invoices/'.$secondInvoice->hims_invoice_reference)
            ->assertOk()
            ->assertJsonPath('data.hims_invoice_reference', $secondInvoice->hims_invoice_reference)
            ->assertJsonPath('data.invoice_number', 'SI-0002');

        $this->withHeaders(['X-API-Key' => self::FINANCE_API_KEY])
            ->patchJson('/api/v1/integrations/finance/invoices/'.$secondInvoice->hims_invoice_reference.'/payment-status', [
                'finance_status' => 'paid',
                'voucher_number' => 'DV-2026-9901',
                'paid_amount' => 1200.00,
                'paid_at' => now()->subMinute()->toIso8601String(),
                'payment_method' => 'EFT',
            ])
            ->assertOk()
            ->assertJsonPath('data.finance.status', 'paid')
            ->assertJsonPath('data.finance.dv_number', 'DV-2026-9901');

        // 7. Vendor sees Paid status and DV number in Supplier Portal
        $this->actingAs($vendorFinance)
            ->get(route('supplier.invoices.index'))
            ->assertOk()
            ->assertSee('DV-2026-9901')
            ->assertSee('Paid');
    }

    public function test_manager_can_configure_fiscal_year_budget_and_cannot_reduce_below_encumbered_floor(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $costCenter = CostCenter::create([
            'code' => 'CC-ER-01',
            'name' => 'Emergency Room',
            'department' => 'Emergency',
            'is_active' => true,
        ]);

        // Create FY 2027 budget allocation
        $this->actingAs($manager)
            ->post(route('inventory.finance.budgets.save'), [
                'cost_center_id' => $costCenter->id,
                'fiscal_year' => 2027,
                'allocated_budget' => 750000.00,
            ])
            ->assertRedirect(route('inventory.finance.budgets', ['fiscal_year' => 2027]));

        $budget = CostCenterBudget::where('cost_center_id', $costCenter->id)
            ->where('fiscal_year', 2027)
            ->firstOrFail();
        $this->assertSame(750000.0, (float) $budget->allocated_budget);
        $this->assertTrue(AuditLog::where('action', AuditAction::SavedCostCenterBudget->value)->exists());

        // Simulate committed/spent floor of 200,000 and verify reduction below floor is rejected
        $budget->update([
            'hard_encumbered' => 150000.00,
            'spent_amount' => 50000.00,
        ]);

        $this->actingAs($manager)
            ->post(route('inventory.finance.budgets.save'), [
                'cost_center_id' => $costCenter->id,
                'fiscal_year' => 2027,
                'allocated_budget' => 150000.00,
            ])
            ->assertSessionHasErrors('allocated_budget');

        $this->assertSame(750000.0, (float) $budget->fresh()->allocated_budget);
    }
}
