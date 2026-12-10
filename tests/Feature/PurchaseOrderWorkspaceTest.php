<?php

namespace Tests\Feature;

use App\Enums\SupplierAccreditationStatus;
use App\Models\AuditLog;
use App\Models\CostCenter;
use App\Models\CostCenterBudget;
use App\Models\InventoryItem;
use App\Models\ProcurementAuditLog;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Procurement\BudgetEncumbranceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Concerns\CreatesDockShipment;
use Tests\TestCase;

class PurchaseOrderWorkspaceTest extends TestCase
{
    use RefreshDatabase;
    use CreatesDockShipment;

    public function test_procurement_tabs_query_and_render_only_the_selected_workspace(): void
    {
        $manager = User::factory()->superAdministrator()->create();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->actingAs($manager)->get(route('inventory.purchases'))
            ->assertOk()
            ->assertSee('Purchase Order Pipeline')
            ->assertDontSee('Append-Only Procurement Audit Ledger');

        $orderQueries = implode("\n", $queries);
        foreach (['sourcing_rfqs', 'purchase_requests', 'approval_chains', 'procurement_audit_logs'] as $table) {
            $this->assertStringNotContainsString($table, $orderQueries);
        }

        $queries = [];
        $this->actingAs($manager)->get(route('inventory.purchases', ['tab' => 'audit_trail']))
            ->assertOk()
            ->assertSee('Append-Only Procurement Audit Ledger')
            ->assertDontSee('Purchase Order Pipeline');

        $auditQueries = implode("\n", $queries);
        $this->assertStringContainsString('procurement_audit_logs', $auditQueries);
        foreach (['sourcing_rfqs', 'purchase_orders', 'approval_chains', 'supplier_products'] as $table) {
            $this->assertStringNotContainsString($table, $auditQueries);
        }
    }

    public function test_procurement_tab_request_returns_only_the_server_authorized_workspace_fragment(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $url = route('inventory.purchases', ['tab' => 'legacy_canvass']);
        $full = $this->actingAs($manager)->get($url)->assertOk();
        $fragment = $this->actingAs($manager)->withHeader('X-Procurement-Tab', '1')->get($url)
            ->assertOk()
            ->assertSee('data-procurement-active-tab="legacy_canvass"', false)
            ->assertDontSee('data-procurement-header');

        $this->assertStringContainsString('no-store', $fragment->headers->get('Cache-Control'));
        $this->assertLessThan(strlen($full->getContent()), strlen($fragment->getContent()));

        $this->actingAs($manager)->withHeader('X-Procurement-Tab', '1')
            ->get(route('inventory.purchases', ['tab' => 'audit_trail']))
            ->assertOk()
            ->assertSee('data-procurement-active-tab="orders_revisions"', false)
            ->assertDontSee('Append-Only Procurement Audit Ledger');
    }

    public function test_unavailable_procurement_tab_does_not_query_or_render_restricted_data(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->actingAs($manager)->get(route('inventory.purchases', ['tab' => 'audit_trail']))
            ->assertOk()
            ->assertSee('Purchase Order Pipeline')
            ->assertDontSee('Append-Only Procurement Audit Ledger');

        $this->assertStringNotContainsString('procurement_audit_logs', implode("\n", $queries));
    }

    public function test_orders_tab_shows_consumption_guidance_but_defers_supplier_catalog_until_item_selection(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $this->item();
        $this->supplier();
        $this->costCenter();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->actingAs($manager)->get(route('inventory.purchases'))
            ->assertOk()
            ->assertSee('Prepare Purchase Order');

        $sql = implode("\n", $queries);
        $this->assertStringContainsString('stock_movements', $sql);
        $this->assertStringNotContainsString('supplier_products', $sql);
    }

    public function test_order_creation_shows_priority_stock_reorder_level_and_zero_history_average(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $this->supplier();
        $this->costCenter();

        $this->actingAs($manager)->get(route('inventory.purchases'))
            ->assertOk()
            ->assertSee('Average consumption (units/day, last 90 days)')
            ->assertSee('Medium priority; stock 12; reorder 20; No recorded consumption');

        $this->actingAs($manager)->get(route('inventory.purchases.item-context', $item))
            ->assertOk()
            ->assertJsonPath('item.average_consumption_units_per_day_90d', 0)
            ->assertJsonPath('item.average_consumption_label', 'No recorded consumption')
            ->assertJsonPath('item.reorder_level', 20);
    }

    public function test_request_and_sourcing_item_choices_show_consumption_before_submission(): void
    {
        $manager = User::factory()->superAdministrator()->create();
        $this->item();

        foreach (['enterprise_s2p', 'legacy_canvass', 'sourcing_rfqs'] as $tab) {
            $this->actingAs($manager)->get(route('inventory.purchases', ['tab' => $tab]))
                ->assertOk()
                ->assertSee('average consumption (units/day, last 90 days): No recorded consumption')
                ->assertSee('current stock 12; reorder level 20');
        }
    }

    public function test_item_context_loads_only_selected_item_and_authorized_supplier_terms(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $otherItem = $this->item('Other Supply', 'MED-OTHER-02');
        $supplier = $this->supplier();
        $product = SupplierProduct::create([
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'minimum_order_quantity' => 5,
            'is_active' => true,
        ]);
        SupplierPrice::create([
            'supplier_product_id' => $product->id,
            'unit_price' => 99.75,
            'currency' => 'PHP',
            'minimum_order_quantity' => 10,
            'effective_from' => today()->subDay(),
            'created_by' => $manager->id,
        ]);
        $inactiveSupplier = $this->supplier('Inactive Supplier');
        $inactiveSupplier->update(['status' => 'inactive']);
        SupplierProduct::create([
            'supplier_id' => $inactiveSupplier->id,
            'item_id' => $item->id,
            'is_active' => true,
        ]);
        $this->actingAs($manager)->get(route('inventory.purchases.item-context', $item))
            ->assertOk()
            ->assertJsonPath('item.current_stock', 12)
            ->assertJsonPath("supplier_terms.{$supplier->id}:{$item->id}.unit_cost", 99.75)
            ->assertJsonPath("supplier_terms.{$supplier->id}:{$item->id}.minimum_order_quantity", 10)
            ->assertJsonCount(1, 'supplier_terms')
            ->assertDontSee($otherItem->sku);

        $this->actingAs(User::factory()->viewer()->create())
            ->get(route('inventory.purchases.item-context', $item))
            ->assertForbidden();
        $item->update(['status' => 'inactive']);
        $this->actingAs($manager)->get(route('inventory.purchases.item-context', $item))
            ->assertNotFound();
    }

    private function item(string $name = 'Infusion Pump Set', string $sku = 'MED-PUMP-01', float $cost = 125.50): InventoryItem
    {
        return InventoryItem::create([
            'name' => $name,
            'sku' => $sku,
            'unit' => 'set',
            'quantity_on_hand' => 12,
            'reorder_level' => 20,
            'unit_cost' => $cost,
            'lead_time_days' => 7,
            'status' => 'active',
        ]);
    }

    private function supplier(string $name = 'Accredited Medical Supply'): Supplier
    {
        return Supplier::create([
            'name' => $name,
            'status' => 'active',
            'accreditation_status' => SupplierAccreditationStatus::Approved,
            'standard_lead_time_days' => 5,
            'payment_terms' => 'Net 30',
            'address' => '10 Registered Avenue, Quezon City',
            'delivery_address' => '25 Dispatch Road, Pasig City',
        ]);
    }

    private function costCenter(float $budgetAmount = 1000000): CostCenter
    {
        $costCenter = CostCenter::create([
            'name' => 'Clinical Supply',
            'code' => 'CC-CLINICAL',
            'department' => 'Inventory',
            'is_active' => true,
        ]);

        CostCenterBudget::create([
            'cost_center_id' => $costCenter->id,
            'fiscal_year' => (int) now()->format('Y'),
            'allocated_budget' => $budgetAmount,
            'soft_encumbered' => 0,
            'hard_encumbered' => 0,
            'spent_amount' => 0,
            'currency' => 'PHP',
        ]);

        return $costCenter;
    }

    public function test_workspace_renders_real_creation_context_pipeline_filters_review_and_details(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $supplier = $this->supplier();
        $this->costCenter();

        PurchaseOrder::create([
            'po_number' => 'PO-WORKSPACE-DETAIL',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 8,
            'unit_cost' => 125.50,
            'total_amount' => 1004,
            'status' => 'approved',
            'delivery_date' => now()->addDays(5),
            'requested_at' => now(),
        ]);

        $this->actingAs($manager)->get('/inventory/purchases')
            ->assertOk()
            ->assertSee('Procurement &amp; Purchase Orders', false)
            ->assertSee('x-show="activeTab === \'orders_revisions\'" x-cloak class="grid grid-cols-1 gap-3.5 sm:grid-cols-2 lg:grid-cols-4 xl:gap-4"', false)
            ->assertSee('Prepare Purchase Order')
            ->assertSee('Purchase Order Pipeline')
            ->assertSee(route('inventory.purchases', ['po_status' => 'open']).'#purchase-orders', false)
            ->assertSee(route('inventory.purchases', ['po_status' => 'awaiting_approval']).'#purchase-orders', false)
            ->assertSee(route('inventory.purchases', ['po_status' => 'in_fulfillment']).'#purchase-orders', false)
            ->assertSee(route('inventory.purchases', ['po_date' => 'overdue']).'#purchase-orders', false)
            ->assertSee('name="item_id"', false)
            ->assertSee('name="quantity"', false)
            ->assertSee('name="supplier_id"', false)
            ->assertDontSee('Search accredited suppliers...')
            ->assertDontSee('type="checkbox" name="supplier_ids[]"', false)
            ->assertDontSee('Publish Sourcing RFQ Package')
            ->assertDontSee('Append-Only Procurement Audit Ledger')
            ->assertDontSee('Hold Ctrl/Cmd')
            ->assertSee('On hand')
            ->assertSee('Reorder point')
            ->assertSee('90-day demand')
            ->assertSee('Suggested reorder quantity')
            ->assertSee($item->name)
            ->assertSee($supplier->name)
            ->assertSee('Supplier pickup location')
            ->assertSee('10 Registered Avenue, Quezon City')
            ->assertSee('selectedPo.supplier_location', false)
            ->assertDontSee('25 Dispatch Road, Pasig City')
            ->assertSee('Review Purchase Order')
            ->assertSee('Confirm &amp; create PO', false)
            ->assertSee('id="po-search"', false)
            ->assertSee('id="po-status"', false)
            ->assertSee('id="po-date"', false)
            ->assertSee('More filters')
            ->assertSee('PO-WORKSPACE-DETAIL')
            ->assertSee('purchase-order-details')
            ->assertSee('openPurchaseOrderDetails', false)
            ->assertSee('picklist-devices.png', false)
            ->assertSee('border-success-300', false)
            ->assertSee('lg:grid-cols-[minmax(19rem,0.82fr)_minmax(0,1.65fr)]', false)
            ->assertDontSee('name="unit_cost"', false)
            ->assertDontSee('name="status"', false);
    }

    public function test_workspace_excludes_future_dated_purchase_orders(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 10, 2, 12, 0, 0, 'Asia/Manila'));

        $manager = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $supplier = $this->supplier();

        foreach ([
            ['po_number' => 'PO-CURRENT-DATE', 'requested_at' => now()],
            ['po_number' => 'PO-FUTURE-DATE', 'requested_at' => now()->addDay()],
            ['po_number' => 'PO-FUTURE-DISPATCH', 'requested_at' => now()->subDay(), 'dispatched_at' => now()->addDay()],
            ['po_number' => 'PO-FUTURE-RECEIPT', 'requested_at' => now()->subDay(), 'received_at' => now()->addDay()],
        ] as $attributes) {
            PurchaseOrder::create($attributes + [
                'supplier_id' => $supplier->id,
                'item_id' => $item->id,
                'quantity' => 1,
                'unit_cost' => 125.50,
                'total_amount' => 125.50,
                'status' => 'received',
            ]);
        }

        $this->actingAs($manager)->get('/inventory/purchases')
            ->assertOk()
            ->assertSee('PO-CURRENT-DATE')
            ->assertDontSee('PO-FUTURE-DATE')
            ->assertDontSee('PO-FUTURE-DISPATCH')
            ->assertDontSee('PO-FUTURE-RECEIPT');
    }

    public function test_supplier_catalog_price_and_minimum_order_are_enforced_server_side(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $item = $this->item(cost: 125.50);
        $supplier = $this->supplier();
        $costCenter = $this->costCenter();
        $product = SupplierProduct::create([
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'minimum_order_quantity' => 5,
            'lead_time_days' => 3,
            'is_active' => true,
        ]);
        SupplierPrice::create([
            'supplier_product_id' => $product->id,
            'unit_price' => 99.75,
            'currency' => 'PHP',
            'minimum_order_quantity' => 10,
            'effective_from' => today()->subDay(),
            'created_by' => $manager->id,
        ]);

        $this->actingAs($manager)->post('/inventory/purchases/orders', [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 5,
        ])->assertSessionHasErrors('purchase_order');
        $this->assertDatabaseCount('purchase_orders', 0);

        $this->actingAs($manager)->post('/inventory/purchases/orders', [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 10,
            'unit_cost' => 0.01,
            'status' => 'received',
        ])->assertSessionHas('success');

        $po = PurchaseOrder::firstOrFail();
        $this->assertSame(99.75, (float) $po->unit_cost);
        $this->assertSame(997.50, (float) $po->total_amount);
        $this->assertSame('pending_approval', $po->status);
        $this->assertSame(today()->addDays(3)->toDateString(), $po->delivery_date?->toDateString());
        $this->assertSame(12, $item->fresh()->quantity_on_hand);
        $this->assertDatabaseHas('po_line_items', [
            'purchase_order_id' => $po->id,
            'ordered_quantity' => 10,
            'unit_price' => 99.75,
        ]);
    }

    public function test_invalid_or_ineligible_order_input_creates_no_records(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $supplier = $this->supplier();

        $this->actingAs($manager)->post('/inventory/purchases/orders', [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 0,
        ])->assertSessionHasErrors(['cost_center_id', 'quantity']);

        $supplier->update(['status' => 'inactive']);
        $item->update(['status' => 'inactive']);
        $costCenter = $this->costCenter();

        $this->actingAs($manager)->post('/inventory/purchases/orders', [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 1,
        ])->assertSessionHasErrors(['supplier_id', 'item_id']);

        $this->assertDatabaseCount('purchase_orders', 0);
        $this->assertDatabaseCount('po_line_items', 0);
    }

    public function test_creation_failure_rolls_back_order_line_budget_and_audit_records(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $supplier = $this->supplier();
        $costCenter = $this->costCenter();

        $this->mock(BudgetEncumbranceService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('convertSoftToHardEncumbrance')
                ->once()
                ->andThrow(new RuntimeException('Simulated budget write failure'));
        });

        $this->actingAs($manager)->post('/inventory/purchases/orders', [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 4,
        ])->assertSessionHasErrors('purchase_order');

        $this->assertDatabaseCount('purchase_orders', 0);
        $this->assertDatabaseCount('po_line_items', 0);
        $this->assertDatabaseCount('approval_chains', 0);
        $this->assertDatabaseCount('procurement_audit_logs', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertSame(0.0, (float) $costCenter->currentBudget()?->hard_encumbered);
    }

    public function test_search_status_date_and_empty_state_filters_use_real_purchase_orders(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $supplier = $this->supplier();

        PurchaseOrder::create([
            'po_number' => 'PO-FILTER-MATCH',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 2,
            'unit_cost' => 125.50,
            'total_amount' => 251,
            'status' => 'approved',
            'delivery_date' => today()->subDay(),
            'requested_at' => now()->subDays(2),
        ]);
        PurchaseOrder::create([
            'po_number' => 'PO-FILTER-HIDDEN',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 1,
            'unit_cost' => 125.50,
            'total_amount' => 125.50,
            'status' => 'cancelled',
            'delivery_date' => today()->addWeek(),
            'requested_at' => now()->subDays(40),
        ]);
        PurchaseOrder::create([
            'po_number' => 'PO-FILTER-FUTURE',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 1,
            'unit_cost' => 125.50,
            'total_amount' => 125.50,
            'status' => 'approved',
            'requested_at' => now()->addDay(),
        ]);
        PurchaseOrder::create([
            'po_number' => 'PO-FILTER-DRAFT-OVERDUE',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 1,
            'unit_cost' => 125.50,
            'total_amount' => 125.50,
            'status' => 'draft',
            'delivery_date' => today()->subDay(),
            'requested_at' => now()->subDays(2),
        ]);
        PurchaseOrder::create([
            'po_number' => 'PO-FILTER-AWAITING',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 1,
            'unit_cost' => 125.50,
            'total_amount' => 125.50,
            'status' => 'pending_approval',
            'requested_at' => now(),
        ]);
        PurchaseOrder::create([
            'po_number' => 'PO-FILTER-FULFILLMENT',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 1,
            'unit_cost' => 125.50,
            'total_amount' => 125.50,
            'status' => 'dispatched',
            'requested_at' => now(),
            'dispatched_at' => now(),
        ]);

        $this->actingAs($manager)->get('/inventory/purchases?po_search=FILTER-MATCH&po_status=approved&po_date=7')
            ->assertOk()
            ->assertSee('PO-FILTER-MATCH')
            ->assertDontSee('PO-FILTER-HIDDEN');

        $this->actingAs($manager)->get('/inventory/purchases?po_date=overdue')
            ->assertOk()
            ->assertSee('PO-FILTER-MATCH')
            ->assertDontSee('PO-FILTER-HIDDEN')
            ->assertDontSee('PO-FILTER-DRAFT-OVERDUE');

        $this->actingAs($manager)->get('/inventory/purchases?po_status=open')
            ->assertOk()
            ->assertViewHas('purchaseOrders', fn ($orders) => $orders->total() === 2
                && $orders->contains('po_number', 'PO-FILTER-MATCH')
                && $orders->contains('po_number', 'PO-FILTER-FULFILLMENT')
                && ! $orders->contains('po_number', 'PO-FILTER-AWAITING'))
            ->assertSee('<option value="open" selected>Open</option>', false)
            ->assertSee('PO-FILTER-MATCH')
            ->assertSee('PO-FILTER-FULFILLMENT')
            ->assertDontSee('PO-FILTER-HIDDEN')
            ->assertDontSee('PO-FILTER-FUTURE')
            ->assertDontSee('PO-FILTER-DRAFT-OVERDUE');

        $this->actingAs($manager)->get('/inventory/purchases?po_status=awaiting_approval')
            ->assertOk()
            ->assertViewHas('purchaseOrders', fn ($orders) => $orders->total() === 1
                && $orders->contains('po_number', 'PO-FILTER-AWAITING'))
            ->assertSee('<option value="awaiting_approval" selected>Awaiting Approval</option>', false)
            ->assertSee('PO-FILTER-AWAITING');

        $this->actingAs($manager)->get('/inventory/purchases?po_status=in_fulfillment')
            ->assertOk()
            ->assertViewHas('purchaseOrders', fn ($orders) => $orders->total() === 1
                && $orders->contains('po_number', 'PO-FILTER-FULFILLMENT'))
            ->assertSee('<option value="in_fulfillment" selected>In Fulfillment</option>', false)
            ->assertSee('PO-FILTER-FULFILLMENT');

        $this->actingAs($manager)->get('/inventory/purchases?po_search=NO-SUCH-ORDER')
            ->assertOk()
            ->assertSee('No purchase orders found');
    }

    public function test_creator_filter_only_lists_users_allowed_to_create_purchase_orders(): void
    {
        $viewer = User::factory()->viewer()->create(['name' => 'Viewer Cannot Issue PO']);
        $creator = User::factory()->inventoryManager()->create(['name' => 'Authorized PO Creator']);
        $otherCreator = User::factory()->superAdministrator()->create(['name' => 'Executive PO Creator']);
        User::factory()->inventoryManager()->create(['name' => 'Inactive PO Creator', 'status' => 'inactive']);
        $item = $this->item();
        $supplier = $this->supplier();

        PurchaseOrder::create([
            'po_number' => 'PO-CREATOR-MATCH',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 2,
            'unit_cost' => 125.50,
            'total_amount' => 251,
            'status' => 'pending_approval',
            'created_by_user_id' => $creator->id,
            'requested_at' => now(),
        ]);
        PurchaseOrder::create([
            'po_number' => 'PO-CREATOR-HIDDEN',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 1,
            'unit_cost' => 125.50,
            'total_amount' => 125.50,
            'status' => 'pending_approval',
            'created_by_user_id' => $otherCreator->id,
            'requested_at' => now()->subMinute(),
        ]);

        $filtered = $this->actingAs($creator)->get('/inventory/purchases?created_by_user_id='.$creator->id);
        $filtered->assertOk();
        $filteredContent = $filtered->getContent();
        $this->assertTrue(str_contains($filteredContent, 'id="po-creator"'));
        $this->assertTrue(str_contains($filteredContent, 'Authorized PO Creator'));
        $this->assertTrue(str_contains($filteredContent, 'Executive PO Creator'));
        $this->assertFalse(str_contains($filteredContent, 'Viewer Cannot Issue PO'));
        $this->assertFalse(str_contains($filteredContent, 'Inactive PO Creator'));
        $this->assertTrue(str_contains($filteredContent, 'PO-CREATOR-MATCH'));
        $this->assertSame(1, substr_count($filteredContent, 'data-purchase-order-row'));

        $invalidFilter = $this->actingAs($creator)->get('/inventory/purchases?created_by_user_id='.$viewer->id);
        $invalidFilter->assertOk();
        $invalidContent = $invalidFilter->getContent();
        $this->assertTrue(str_contains($invalidContent, 'PO-CREATOR-MATCH'));
        $this->assertTrue(str_contains($invalidContent, 'PO-CREATOR-HIDDEN'));
        $this->assertSame(2, substr_count($invalidContent, 'data-purchase-order-row'));
    }

    public function test_read_only_users_cannot_create_orders_or_receive_sensitive_price_context(): void
    {
        $viewer = User::factory()->viewer()->create();
        $item = $this->item(cost: 98765.43);
        $supplier = $this->supplier();
        $costCenter = $this->costCenter();

        $this->actingAs($viewer)->get('/inventory/purchases')
            ->assertOk()
            ->assertDontSee('id="direct-po-form"', false)
            ->assertDontSee('10 Registered Avenue, Quezon City')
            ->assertDontSee('98765.43');

        $this->actingAs($viewer)->post('/inventory/purchases/orders', [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 1,
        ])->assertForbidden();

        $this->assertDatabaseCount('purchase_orders', 0);
    }

    public function test_existing_approval_actions_enforce_maker_checker_and_audit_the_decision(): void
    {
        $this->withoutVite();
        $issuer = User::factory()->inventoryManager()->create();
        $approver = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $supplier = $this->supplier();
        $costCenter = $this->costCenter();

        $payload = [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 2,
        ];
        $this->actingAs($issuer)->post('/inventory/purchases/orders', $payload)->assertSessionHas('success');
        $po = PurchaseOrder::firstOrFail();
        $chain = $po->approvalChain;

        $this->actingAs($approver)
            ->get(route('inventory.purchases', ['tab' => 'doa_approvals']))
            ->assertOk()
            ->assertSee('Commitment amount')
            ->assertDontSee('Purchase order total');

        $po->lines()->create([
            'item_id' => $item->id,
            'line_number' => 2,
            'ordered_quantity' => 1,
            'unit_price' => 125.50,
            'total_line_amount' => 125.50,
        ]);
        $this->actingAs($approver)
            ->get(route('inventory.purchases', ['tab' => 'doa_approvals']))
            ->assertOk()
            ->assertSee('Purchase order total');

        $this->actingAs($issuer)
            ->post(route('inventory.purchases.approval-chains.approve', $chain))
            ->assertSessionHasErrors('approval');
        $this->assertSame('pending_approval', $po->fresh()->status);

        $this->actingAs($approver)
            ->post(route('inventory.purchases.approval-chains.approve', [
                'chain' => $chain,
                'approval_page' => 1,
                'approval_search' => $po->po_number,
                'approval_type' => 'purchase_order',
            ]), ['decision_notes' => 'Budget and need verified.'])
            ->assertSessionHasErrors('approval');

        $this->assertSame('pending_approval', $po->fresh()->status);
        $superAdmin = User::factory()->superAdministrator()->create();
        $this->actingAs($superAdmin)
            ->post(route('inventory.purchases.approval-chains.approve', [
                'chain' => $chain,
                'approval_page' => 1,
                'approval_search' => $po->po_number,
                'approval_type' => 'purchase_order',
            ]), ['decision_notes' => 'Interim Finance review.'])
            ->assertRedirect(route('inventory.purchases', [
                'tab' => 'doa_approvals',
                'approval_page' => 1,
                'approval_search' => $po->po_number,
                'approval_type' => 'purchase_order',
            ]).'#approval-chain-'.$chain->id)
            ->assertSessionHas('success');

        $this->assertSame('pending_approval', $po->fresh()->status);
        $this->actingAs($approver)
            ->post(route('inventory.purchases.approval-chains.approve', [
                'chain' => $chain,
                'approval_page' => 1,
                'approval_search' => $po->po_number,
                'approval_type' => 'purchase_order',
            ]), ['decision_notes' => 'Supply Chain approval.'])
            ->assertSessionHas('success');
        $this->assertSame('approved', $po->fresh()->status);
        $approvalReference = $chain->steps()->where('required_role', 'finance_reviewer')->firstOrFail()->digital_signature_token;
        $this->assertSame($approvalReference, ProcurementAuditLog::query()
            ->where('entity_name', 'ApprovalChain')
            ->where('entity_id', $chain->id)
            ->where('action_type', 'approved_procurement_step')
            ->firstOrFail()
            ->new_values['approval_reference']);
        $this->actingAs($approver)->get(route('inventory.purchases'))->assertDontSee($approvalReference);
        $this->actingAs(User::factory()->auditor()->create())
            ->get(route('inventory.purchases', ['tab' => 'audit_trail']))
            ->assertSee($approvalReference);
        $this->assertDatabaseHas('procurement_audit_logs', [
            'entity_name' => 'PurchaseOrder',
            'entity_id' => $po->id,
            'action_type' => 'approved_purchase_order',
        ]);
        $this->assertTrue(AuditLog::where('target_id', $po->id)
            ->where('action', 'approved_purchase_order')->exists());

        $this->actingAs($issuer)->post('/inventory/purchases/orders', $payload)->assertSessionHas('success');
        $rejectedPo = PurchaseOrder::latest('id')->firstOrFail();
        $this->actingAs($superAdmin)
            ->post(route('inventory.purchases.approval-chains.reject', ['chain' => $rejectedPo->approvalChain, 'approval_page' => 1]), [
                'rejection_reason' => 'Replenishment is no longer required.',
            ])
            ->assertRedirect(route('inventory.purchases', ['tab' => 'doa_approvals', 'approval_page' => 1]).'#approval-chain-'.$rejectedPo->approvalChain->id)
            ->assertSessionHas('info');

        $this->assertSame('cancelled', $rejectedPo->fresh()->status);
        $this->assertSame(0.0, (float) $rejectedPo->fresh()->total_encumbered_amount);
        $this->assertDatabaseHas('procurement_audit_logs', [
            'entity_name' => 'PurchaseOrder',
            'entity_id' => $rejectedPo->id,
            'action_type' => 'rejected_purchase_order',
        ]);
    }

    public function test_super_administrator_and_inventory_manager_can_approve_purchase_order_directly_in_pipeline(): void
    {
        $issuer = User::factory()->inventoryManager()->create();
        $managerApprover = User::factory()->inventoryManager()->create();
        $superAdmin = User::factory()->superAdministrator()->create();
        $item = $this->item();
        $supplier = $this->supplier();
        $costCenter = $this->costCenter();

        $payload = [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 2,
        ];

        // 1. Issuer creates PO
        $this->actingAs($issuer)->post('/inventory/purchases/orders', $payload)->assertSessionHas('success');
        $po1 = PurchaseOrder::firstOrFail();

        // 2. Issuer cannot approve their own PO directly in the pipeline (Segregation of Duties)
        $this->actingAs($issuer)
            ->post(route('inventory.purchases.orders.approve', $po1))
            ->assertSessionHasErrors('approval');
        $this->assertSame('pending_approval', $po1->fresh()->status);

        // 3. Inventory Managers cannot substitute for the unstaffed Finance role.
        $this->actingAs($managerApprover)
            ->post(route('inventory.purchases.orders.approve', $po1))
            ->assertSessionHasErrors('approval');
        $this->assertSame('pending_approval', $po1->fresh()->status);

        // 4. A Super Administrator can complete the PO chain as the interim executive approver.
        $this->actingAs($superAdmin)
            ->post(route('inventory.purchases.orders.approve', $po1))
            ->assertSessionHas('success', "Purchase Order {$po1->po_number} approved successfully.");
        $this->assertSame('approved', $po1->fresh()->status);
        $this->assertDatabaseHas('approval_steps', [
            'approval_chain_id' => $po1->approvalChain->id,
            'required_role' => 'finance_reviewer',
            'approver_user_id' => $superAdmin->id,
            'status' => 'approved',
        ]);
        $this->assertSame(2, $po1->approvalChain->steps()
            ->where('approver_user_id', $superAdmin->id)
            ->where('status', 'approved')
            ->count());
        $approvedMessage = "Purchase Order {$po1->po_number} approved successfully.";
        $approvedPage = $this->actingAs($superAdmin)->get('/inventory/purchases');
        $approvedPage->assertOk()->assertSee('himsToastNotifications', false);
        $this->assertSame(1, substr_count($approvedPage->getContent(), $approvedMessage));
        $this->assertDatabaseHas('procurement_audit_logs', [
            'entity_name' => 'PurchaseOrder',
            'entity_id' => $po1->id,
            'action_type' => 'approved_purchase_order',
        ]);

        // 5. A Super Administrator may complete the full chain for another PO.
        $this->actingAs($issuer)->post('/inventory/purchases/orders', $payload)->assertSessionHas('success');
        $po2 = PurchaseOrder::latest('id')->firstOrFail();

        $this->actingAs($superAdmin)
            ->post(route('inventory.purchases.orders.approve', $po2))
            ->assertSessionHas('success', "Purchase Order {$po2->po_number} approved successfully.");
        $this->assertSame('approved', $po2->fresh()->status);

        // 6. Assert the Super Administrator can approve their own PO.
        $this->actingAs($superAdmin)->post('/inventory/purchases/orders', $payload)->assertSessionHas('success');
        $po3 = PurchaseOrder::latest('id')->firstOrFail();
        $this->assertSame($superAdmin->id, $po3->created_by_user_id);

        $this->actingAs($superAdmin)->get('/inventory/purchases')
            ->assertOk()
            ->assertSeeInOrder([
                route('inventory.purchases.orders.approve', $po3),
                route('inventory.purchases.orders.cancel', $po3),
                route('inventory.purchases.orders.reject', $po3),
            ], false);

        $this->actingAs($superAdmin)
            ->post(route('inventory.purchases.orders.approve', $po3))
            ->assertSessionHas('success', "Purchase Order {$po3->po_number} approved successfully.");
        $this->assertSame('approved', $po3->fresh()->status);
    }

    public function test_lapsed_delivery_date_must_be_rescheduled_before_approval(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 10, 2, 9, 0, 0, 'Asia/Manila'));

        $issuer = User::factory()->inventoryManager()->create();
        $approver = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $supplier = $this->supplier();
        $costCenter = $this->costCenter();

        $this->actingAs($issuer)->post('/inventory/purchases/orders', [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 2,
            'delivery_date' => '2026-10-03',
        ])->assertSessionHas('success');

        $po = PurchaseOrder::firstOrFail();
        $approveUrl = route('inventory.purchases.orders.approve', $po);
        $this->travelTo(CarbonImmutable::create(2026, 10, 4, 9, 0, 0, 'Asia/Manila'));
        $this->flushSession();

        $this->actingAs($approver)
            ->post(route('inventory.purchases.approval-chains.approve', $po->approvalChain))
            ->assertSessionHasErrors('approval');
        $this->assertSame('pending_approval', $po->fresh()->status);

        $superAdmin = User::factory()->superAdministrator()->create();
        $this->actingAs($superAdmin)->get('/inventory/purchases')
            ->assertOk()
            ->assertSee('Update Delivery Date &amp; Approve', false)
            ->assertSee('name="revised_delivery_date"', false)
            ->assertSee('min="2026-10-05"', false);

        $this->actingAs($superAdmin)->post($approveUrl)
            ->assertSessionHasErrors(['revised_delivery_date', 'delivery_date_change_reason']);
        $this->assertSame('pending_approval', $po->fresh()->status);
        $this->assertSame('2026-10-03', $po->fresh()->delivery_date?->toDateString());

        $this->actingAs($superAdmin)->post($approveUrl, [
            'approval_po_id' => $po->id,
            'revised_delivery_date' => '2026-10-04',
            'delivery_date_change_reason' => 'Approval was completed after the original expected delivery date.',
        ])->assertSessionHasErrors('revised_delivery_date');
        $this->assertSame('pending_approval', $po->fresh()->status);

        $this->actingAs($superAdmin)->post($approveUrl, [
            'approval_po_id' => $po->id,
            'revised_delivery_date' => '2026-10-05',
            'delivery_date_change_reason' => 'Approval was completed after the original expected delivery date.',
        ])->assertSessionHas('success', "Purchase Order {$po->po_number} approved successfully.");

        $po->refresh();
        $this->assertSame('approved', $po->status);
        $this->assertSame('2026-10-05', $po->delivery_date?->toDateString());

        $dateAudit = ProcurementAuditLog::query()
            ->where('entity_name', 'PurchaseOrder')
            ->where('entity_id', $po->id)
            ->where('action_type', 'amended_purchase_order')
            ->firstOrFail();
        $this->assertSame('2026-10-03', $dateAudit->old_values['delivery_date']);
        $this->assertSame('2026-10-05', $dateAudit->new_values['delivery_date']);
        $this->assertSame(
            'Approval was completed after the original expected delivery date.',
            $dateAudit->new_values['reason'],
        );
        $this->assertTrue(AuditLog::where('target_id', $po->id)
            ->where('action', 'amended_purchase_order')->exists());

        $this->actingAs($approver)->get('/inventory/purchases')
            ->assertOk()
            ->assertSee('Approval was completed after the original expected delivery date.');
    }

    public function test_due_purchase_order_reminders_are_scoped_deduplicated_and_actions_remain_audited(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 10, 2, 9, 0, 0, 'Asia/Manila'));

        $issuer = User::factory()->inventoryManager()->create();
        $approver = User::factory()->inventoryManager()->create();
        $administrator = User::factory()->administrator()->create();
        $superAdmin = User::factory()->superAdministrator()->create();
        $viewer = User::factory()->viewer()->create();

        $this->actingAs($issuer)->post('/inventory/purchases/orders', [
            'supplier_id' => $this->supplier()->id,
            'item_id' => $this->item()->id,
            'cost_center_id' => $this->costCenter()->id,
            'quantity' => 2,
            'delivery_date' => '2026-10-05',
        ])->assertSessionHas('success');

        $po = PurchaseOrder::firstOrFail();

        $this->artisan('procurement:send-approval-reminders')->assertSuccessful();

        foreach ([$superAdmin] as $recipient) {
            $reminder = $recipient->fresh()->notifications->first(
                fn ($notification) => $notification->data['title'] === 'PO approval due soon'
            );
            $this->assertNotNull($reminder);
            $this->assertSame('warning', $reminder->data['priority']);
            $this->assertSame($po->po_number, $reminder->data['route_parameters']['po_search']);
            $this->assertSame($po->id, $reminder->data['route_parameters']['purchase_order']);
        }

        foreach ([$issuer, $approver, $administrator, $viewer] as $nonRecipient) {
            $this->assertFalse($nonRecipient->fresh()->notifications->contains(
                fn ($notification) => $notification->data['title'] === 'PO approval due soon'
            ));
        }

        $this->artisan('procurement:send-approval-reminders')->assertSuccessful();
        $this->assertSame(1, $superAdmin->fresh()->notifications->where('data.title', 'PO approval due soon')->count());

        $this->travelTo(CarbonImmutable::create(2026, 10, 6, 9, 0, 0, 'Asia/Manila'));
        $this->artisan('procurement:send-approval-reminders')->assertSuccessful();

        $overdue = $superAdmin->fresh()->notifications->first(
            fn ($notification) => $notification->data['title'] === 'Overdue PO approval'
        );
        $this->assertNotNull($overdue);
        $this->assertSame('critical', $overdue->data['priority']);

        $this->flushSession();
        $this->actingAs($superAdmin)->post(route('inventory.purchases.orders.approve', $po), [
            'approval_po_id' => $po->id,
            'revised_delivery_date' => '2026-10-07',
            'delivery_date_change_reason' => 'Updated after acting on the overdue approval reminder.',
        ])->assertSessionHas('success', "Purchase Order {$po->po_number} approved successfully.");

        $this->assertSame('approved', $po->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'approved_purchase_order',
            'user_id' => $superAdmin->id,
            'target_id' => (string) $po->id,
        ]);
    }

    public function test_pipeline_rejection_releases_hard_encumbrance_and_records_audit(): void
    {
        $issuer = User::factory()->inventoryManager()->create();
        $superAdmin = User::factory()->superAdministrator()->create();
        $item = $this->item();
        $supplier = $this->supplier();
        $costCenter = $this->costCenter();

        $payload = [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 2,
        ];

        $this->actingAs($issuer)->post('/inventory/purchases/orders', $payload)->assertSessionHas('success');
        $po = PurchaseOrder::latest('id')->firstOrFail();
        $this->assertGreaterThan(0, (float) $po->total_encumbered_amount);

        $this->actingAs($superAdmin)
            ->post(route('inventory.purchases.orders.reject', $po), [
                'rejection_reason' => 'Duplicate order submitted.',
            ])
            ->assertSessionHas('success');

        $rejectedMessage = "Purchase Order {$po->po_number} rejected and reserved funds released.";
        $rejectedPage = $this->actingAs($superAdmin)->get('/inventory/purchases');
        $rejectedPage->assertOk()->assertSee('himsToastNotifications', false);
        $this->assertSame(1, substr_count($rejectedPage->getContent(), $rejectedMessage));

        $this->assertSame('cancelled', $po->fresh()->status);
        $this->assertSame(0.0, (float) $po->fresh()->total_encumbered_amount);
        $this->assertDatabaseHas('procurement_audit_logs', [
            'entity_name' => 'PurchaseOrder',
            'entity_id' => $po->id,
            'action_type' => 'rejected_purchase_order',
        ]);
    }

    public function test_pipeline_ui_renders_approval_buttons_for_eligible_roles(): void
    {
        $issuer = User::factory()->inventoryManager()->create();
        $otherManager = User::factory()->inventoryManager()->create();
        $superAdmin = User::factory()->superAdministrator()->create();
        $warehouseStaff = User::factory()->warehouseStaff()->create();

        $item = $this->item();
        $supplier = $this->supplier();
        $costCenter = $this->costCenter();

        $this->actingAs($issuer)->post('/inventory/purchases/orders', [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 2,
        ])->assertSessionHas('success');
        $po = PurchaseOrder::latest('id')->firstOrFail();

        // 1. Super Admin sees Approve Order and Reject buttons
        $this->actingAs($superAdmin)
            ->get('/inventory/purchases')
            ->assertOk()
            ->assertSee('Approve Order')
            ->assertSee('Reject')
            ->assertSee('selectedPo.approval_steps.length > 1', false)
            ->assertSee(route('inventory.purchases.orders.approve', $po), false)
            ->assertSee(route('inventory.purchases.orders.reject', $po), false);

        // 2. Non-creator Inventory Manager sees Approve Order and Reject buttons
        $this->actingAs($otherManager)
            ->get('/inventory/purchases')
            ->assertOk()
            ->assertSee('Approve Order')
            ->assertSee('Reject');

        // 3. Creator Inventory Manager cannot see Approve Order (SoD)
        $this->actingAs($issuer)
            ->get('/inventory/purchases')
            ->assertOk()
            ->assertDontSee(route('inventory.purchases.orders.approve', $po), false);

        // 4. Warehouse Staff can view workspace but cannot see or execute Approve Order
        $this->actingAs($warehouseStaff)
            ->get('/inventory/purchases')
            ->assertOk()
            ->assertSee('Supplier pickup location')
            ->assertSee('10 Registered Avenue, Quezon City')
            ->assertDontSee('Approve Order');

        $this->actingAs($warehouseStaff)
            ->post(route('inventory.purchases.orders.approve', $po))
            ->assertForbidden();
    }

    public function test_only_creator_can_cancel_a_pending_purchase_order(): void
    {
        $issuer = User::factory()->inventoryManager()->create();
        $otherManager = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $supplier = $this->supplier();
        $costCenter = $this->costCenter();
        $payload = [
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'cost_center_id' => $costCenter->id,
            'quantity' => 2,
        ];

        $this->actingAs($issuer)->post('/inventory/purchases/orders', $payload)->assertSessionHas('success');
        $po = PurchaseOrder::latest('id')->firstOrFail();
        $cancelUrl = route('inventory.purchases.orders.cancel', $po);

        $this->actingAs($issuer)->get('/inventory/purchases')
            ->assertOk()
            ->assertSee($cancelUrl, false)
            ->assertSee('data-confirm-title="Cancel Purchase Order"', false)
            ->assertSee('data-confirm-variant="danger"', false);

        $this->actingAs($otherManager)->get('/inventory/purchases')
            ->assertOk()
            ->assertDontSee($cancelUrl, false);
        $this->actingAs($otherManager)->post($cancelUrl)->assertForbidden();
        $this->assertSame('pending_approval', $po->fresh()->status);

        $this->actingAs($issuer)->post($cancelUrl)
            ->assertRedirect(route('inventory.purchases'))
            ->assertSessionHas('success');

        $cancelledMessage = "Purchase Order {$po->po_number} cancelled and reserved funds released.";
        $cancelledPage = $this->actingAs($issuer)->get('/inventory/purchases');
        $cancelledPage->assertOk()
            ->assertSee('himsToastNotifications', false)
            ->assertSee('border-danger-300', false);
        $this->assertSame(1, substr_count($cancelledPage->getContent(), $cancelledMessage));

        $po->refresh();
        $this->assertSame('cancelled', $po->status);
        $this->assertSame(0.0, (float) $po->total_encumbered_amount);
        $this->assertSame('cancelled', $po->approvalChain->status);
        $this->assertFalse($po->approvalChain->steps()->where('status', 'pending')->exists());
        $this->assertDatabaseHas('procurement_audit_logs', [
            'entity_name' => 'PurchaseOrder',
            'entity_id' => $po->id,
            'action_type' => 'cancelled_purchase_order',
            'user_id' => $issuer->id,
        ]);
        $this->assertTrue(AuditLog::where('target_id', $po->id)
            ->where('action', 'cancelled_purchase_order')->exists());
    }

    public function test_review_purchase_order_and_inbound_receiving_shipment_modals_render_properly(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $item = $this->item();
        $supplier = $this->supplier();
        $costCenter = $this->costCenter();

        // 1. Direct PO creation screen has Review Purchase Order button and pre-selected cost center
        $response = $this->actingAs($manager)->get('/inventory/purchases');
        $response->assertOk()
            ->assertSee('Review Purchase Order')
            ->assertSee('value="'.$costCenter->id.'" selected', false);

        // 2. Inbound receiving dock has Receive Shipment button and the modal inside Alpine component
        $po = PurchaseOrder::create([
            'po_number' => 'PO-RECEIVE-TEST-001',
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'unit_cost' => 100,
            'total_amount' => 1000,
            'status' => 'dispatched',
            'requested_at' => now(),
        ]);
        PurchaseOrderLine::create([
            'purchase_order_id' => $po->id, 'item_id' => $item->id, 'line_number' => 1,
            'ordered_quantity' => 10, 'received_quantity' => 0,
            'unit_price' => 100, 'total_line_amount' => 1000,
            'purchase_unit' => 'piece', 'conversion_factor' => 1,
        ]);

        $this->ensureDockShipment($po);

        $receiveResponse = $this->actingAs($manager)->get('/inventory/receiving');
        $receiveResponse->assertOk()
            ->assertSee('Receive Shipment')
            ->assertSee('showReceiveModal')
            ->assertSee('PO-RECEIVE-TEST-001')
            ->assertSee('Confirm Dock Receipt &amp; Quarantine Stock', false);
    }
}
