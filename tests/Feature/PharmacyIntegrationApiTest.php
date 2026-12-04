<?php

namespace Tests\Feature;

use App\Enums\UserStatus;
use App\Models\CostCenter;
use App\Models\InventoryItem;
use App\Models\ItemBatch;
use App\Models\ItemStockLevel;
use App\Models\MaterialRequisition;
use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PharmacyIntegrationApiTest extends TestCase
{
    use RefreshDatabase;

    private const PHARMACY_KEY = 'synthetic-pharmacy-integration-key-for-tests';

    private const FLEET_KEY = 'synthetic-fleet-integration-key-for-tests';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.pharmacy.api_key_sha256', hash('sha256', self::PHARMACY_KEY));
        config()->set('services.fleet.api_key_sha256', hash('sha256', self::FLEET_KEY));
    }

    public function test_pharmacy_endpoints_enforce_dedicated_api_key_and_fail_closed(): void
    {
        $this->getJson('/api/v1/integrations/pharmacy/catalog')->assertUnauthorized();

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson('/api/v1/integrations/pharmacy/catalog')
            ->assertUnauthorized();

        config()->set('services.pharmacy.api_key_sha256', '');

        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->getJson('/api/v1/integrations/pharmacy/catalog')
            ->assertServiceUnavailable();
    }

    public function test_pharmacy_can_query_catalog_fefo_batches_and_submit_isolated_requisitions(): void
    {
        $pharmacyStaff = User::factory()->pharmacyStaff()->create(['status' => UserStatus::Active]);
        $location = StorageLocation::create([
            'name' => 'Central Pharmacy Warehouse',
            'code' => 'WH-PHARM-01',
            'type' => 'warehouse',
            'status' => 'active',
        ]);
        $medicine = InventoryItem::create([
            'sku' => 'MED-AMOX-500',
            'barcode_value' => '4800001112223',
            'pndf_code' => 'PNDF-AMOX-500',
            'name' => 'Amoxicillin 500mg Capsule',
            'generic_name' => 'Amoxicillin',
            'dosage_form_strength' => '500mg Capsule',
            'unit' => 'box',
            'regulatory_category' => 'PRESCRIPTION',
            'quantity_on_hand' => 100,
            'reserved_quantity' => 10,
            'reorder_level' => 20,
            'status' => 'active',
        ]);
        InventoryItem::create([
            'sku' => 'MED-INACTIVE-01',
            'name' => 'Retired Medicine',
            'unit' => 'box',
            'status' => 'inactive',
        ]);

        $soonerExpiry = today()->addMonths(3)->toDateString();
        $laterExpiry = today()->addYear()->toDateString();
        $batchLater = ItemBatch::create([
            'item_id' => $medicine->id,
            'batch_number' => 'BATCH-LATER',
            'expiry_date' => $laterExpiry,
            'status' => 'active',
        ]);
        $batchSooner = ItemBatch::create([
            'item_id' => $medicine->id,
            'batch_number' => 'BATCH-SOONER',
            'expiry_date' => $soonerExpiry,
            'status' => 'active',
        ]);
        ItemStockLevel::create([
            'item_id' => $medicine->id,
            'storage_location_id' => $location->id,
            'item_batch_id' => $batchLater->id,
            'quantity' => 60,
            'reserved_quantity' => 0,
        ]);
        ItemStockLevel::create([
            'item_id' => $medicine->id,
            'storage_location_id' => $location->id,
            'item_batch_id' => $batchSooner->id,
            'quantity' => 40,
            'reserved_quantity' => 10,
        ]);

        // 1. Catalog returns active items only with FEFO-ordered batches.
        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->getJson('/api/v1/integrations/pharmacy/catalog?in_stock_only=1')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.sku', 'MED-AMOX-500')
            ->assertJsonPath('data.0.pndf_code', 'PNDF-AMOX-500')
            ->assertJsonPath('data.0.available_quantity', 90)
            ->assertJsonPath('data.0.nearest_expiry_date', $soonerExpiry)
            ->assertJsonPath('data.0.batches.0.batch_number', 'BATCH-SOONER')
            ->assertJsonPath('data.0.batches.0.available_quantity', 30)
            ->assertJsonPath('data.0.batches.1.batch_number', 'BATCH-LATER');

        // Lookup by PNDF code works; inactive item returns 404.
        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->getJson('/api/v1/integrations/pharmacy/catalog/PNDF-AMOX-500')
            ->assertOk()
            ->assertJsonPath('data.sku', 'MED-AMOX-500');

        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->getJson('/api/v1/integrations/pharmacy/catalog/MED-INACTIVE-01')
            ->assertNotFound();

        // 2. Non-Pharmacy requisition must not be visible to Pharmacy API.
        $surgeryCostCenter = CostCenter::resolveForDepartment('Surgery');
        $surgeryReq = MaterialRequisition::create([
            'requisition_number' => 'MR-SURGERY-PRIVATE',
            'requesting_user_id' => $pharmacyStaff->id,
            'department' => 'Surgery',
            'cost_center_id' => $surgeryCostCenter?->id,
            'required_date' => today()->addDay(),
            'status' => 'pending_approval',
            'urgency' => 'routine',
        ]);

        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->getJson("/api/v1/integrations/pharmacy/requisitions/{$surgeryReq->requisition_number}")
            ->assertNotFound();

        // 3. Validation checks on POST /requisitions.
        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->postJson('/api/v1/integrations/pharmacy/requisitions', [
                'required_date' => today()->subDay()->toDateString(),
                'items' => [['sku' => 'MED-AMOX-500', 'quantity' => 5]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('required_date');

        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->postJson('/api/v1/integrations/pharmacy/requisitions', [
                'delivery_method' => 'fleet',
                'items' => [['sku' => 'MED-AMOX-500', 'quantity' => 5]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['destination_location', 'delivery_contact_name']);

        // 4. Submit valid Pharmacy replenishment requisition.
        $created = $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->postJson('/api/v1/integrations/pharmacy/requisitions', [
                'external_reference' => 'PMS-REQ-2026-0042',
                'urgency' => 'urgent',
                'required_date' => today()->addDays(2)->toDateString(),
                'delivery_method' => 'fleet',
                'destination_location' => 'Main Building, Ground Floor, Central Pharmacy',
                'delivery_contact_name' => 'Chief Pharmacist',
                'justification' => 'Weekly ward stock replenishment',
                'items' => [
                    ['sku' => 'MED-AMOX-500', 'quantity' => 25],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.department', 'Pharmacy')
            ->assertJsonPath('data.cost_center.code', 'CC-PHARM')
            ->assertJsonPath('data.items.0.sku', 'MED-AMOX-500')
            ->assertJsonPath('data.items.0.requested_quantity', 25)
            ->assertJsonPath('data.items.0.allocation_strategy', 'FEFO');

        $reqNumber = $created->json('data.requisition_number');

        // Pharmacy list shows only the Pharmacy requisition (excludes Surgery).
        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->getJson('/api/v1/integrations/pharmacy/requisitions')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.requisition_number', $reqNumber);

        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->getJson("/api/v1/integrations/pharmacy/requisitions/{$reqNumber}")
            ->assertOk()
            ->assertJsonPath('data.requisition_number', $reqNumber);
    }

    public function test_pharmacy_can_submit_pms_formatted_supply_request_payload(): void
    {
        User::factory()->pharmacyStaff()->create(['status' => UserStatus::Active]);
        InventoryItem::create([
            'sku' => 'FCAST-MASK-3PLY',
            'name' => '3-Ply Surgical Face Mask',
            'dosage_form_strength' => '3-Ply',
            'unit' => 'box',
            'quantity_on_hand' => 200,
            'reserved_quantity' => 0,
            'reorder_level' => 20,
            'status' => 'active',
        ]);

        // Unknown priority fails validation cleanly.
        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->postJson('/api/v1/integrations/pharmacy/requisitions', [
                'priority' => 'SuperDuperInvalid',
                'items' => [
                    ['medicine_code' => 'FCAST-MASK-3PLY', 'quantity_requested' => 10],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('urgency');

        $response = $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->postJson('/api/v1/integrations/pharmacy/requisitions', [
                'pms_request_id' => 1,
                'external_reference' => 'POR-20261204-0001',
                'requesting_department' => 'Pharmacy',
                'request_date' => '2026-12-04',
                'priority' => 'Normal',
                'purpose' => 'Pharmacy stock replenishment',
                'remarks' => 'Regular inventory replenishment',
                'items' => [
                    [
                        'medicine_code' => 'FCAST-MASK-3PLY',
                        'product_name' => '3-Ply Surgical Face Mask',
                        'form_strength' => '3-Ply',
                        'stock_at_request' => 15,
                        'quantity_requested' => 100,
                        'quantity_fulfilled' => 50,
                        'unit' => 'Box',
                        'specifications' => 'Standard 3-ply surgical mask',
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.department', 'Pharmacy')
            ->assertJsonPath('data.cost_center.code', 'CC-PHARM')
            ->assertJsonPath('data.urgency', 'routine')
            ->assertJsonPath('data.items.0.sku', 'FCAST-MASK-3PLY')
            ->assertJsonPath('data.items.0.requested_quantity', 100)
            ->assertJsonPath('data.items.0.issued_quantity', 0);

        $reqNumber = $response->json('data.requisition_number');
        $requisition = MaterialRequisition::with('lines')->where('requisition_number', $reqNumber)->firstOrFail();

        $this->assertStringContainsString('PMS ID: 1', (string) $requisition->justification);
        $this->assertStringContainsString('PMS Ref: POR-20261204-0001', (string) $requisition->justification);
        $this->assertStringContainsString('Pharmacy stock replenishment', (string) $requisition->justification);
        $this->assertStringContainsString('Regular inventory replenishment', (string) $requisition->justification);
        $this->assertStringContainsString('Standard 3-ply surgical mask', (string) $requisition->lines->first()->notes);
        $this->assertStringContainsString('PMS Stock at Request: 15', (string) $requisition->lines->first()->notes);
    }

    public function test_pharmacy_can_match_catalog_items_by_product_name_and_form_strength_without_matching_sku(): void
    {
        User::factory()->pharmacyStaff()->create(['status' => UserStatus::Active]);
        InventoryItem::create([
            'sku' => 'MED-CEFIX-500',
            'name' => 'Cefixime 500mg Tablet',
            'generic_name' => 'Cefixime',
            'dosage_form_strength' => '500mg Tablet',
            'unit' => 'tablet',
            'quantity_on_hand' => 200,
            'reserved_quantity' => 0,
            'reorder_level' => 20,
            'status' => 'active',
        ]);
        InventoryItem::create([
            'sku' => 'MED-CEFIX-200',
            'name' => 'Cefixime 200mg Capsule',
            'generic_name' => 'Cefixime',
            'dosage_form_strength' => '200mg Capsule',
            'unit' => 'capsule',
            'quantity_on_hand' => 150,
            'reserved_quantity' => 0,
            'reorder_level' => 20,
            'status' => 'active',
        ]);

        // 1. Flat single-item payload without SKU (or with non-matching PMS code) matches uniquely via name + form/strength ("Tablet 500 mg" -> "500mg Tablet").
        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->postJson('/api/v1/integrations/pharmacy/requisitions', [
                'product_name' => 'Cefixime',
                'form_strength' => 'Tablet 500 mg',
                'quantity_requested' => 50,
                'unit' => 'Tablet',
                'specifications' => '500 mg per tablet',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.items.0.sku', 'MED-CEFIX-500')
            ->assertJsonPath('data.items.0.requested_quantity', 50);

        // 2. Non-matching PMS medicine_code falls back to product_name + form_strength.
        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->postJson('/api/v1/integrations/pharmacy/requisitions', [
                'external_reference' => 'POR-20261204-0005',
                'items' => [
                    [
                        'medicine_code' => 'PMS-INTERNAL-999',
                        'product_name' => 'Cefixime',
                        'form_strength' => 'Capsule 200 mg',
                        'quantity_requested' => 25,
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.items.0.sku', 'MED-CEFIX-200')
            ->assertJsonPath('data.items.0.requested_quantity', 25);

        // 3. Ambiguous product_name without distinguishing form/strength fails closed with 422.
        $this->withHeader('X-API-Key', self::PHARMACY_KEY)
            ->postJson('/api/v1/integrations/pharmacy/requisitions', [
                'items' => [
                    [
                        'product_name' => 'Cefixime',
                        'quantity_requested' => 10,
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.product_name');
    }
}
