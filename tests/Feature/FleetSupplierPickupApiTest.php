<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\ChainOfCustodyLog;
use App\Models\InventoryItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Shipment;
use App\Models\ShipmentLineItem;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FleetSupplierPickupApiTest extends TestCase
{
    use RefreshDatabase;

    private const FLEET_KEY = 'synthetic-supplier-pickup-key-for-tests';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.fleet.api_key_sha256', hash('sha256', self::FLEET_KEY));
    }

    public function test_logistics2_can_poll_a_po_pickup_and_report_delivery_milestones(): void
    {
        [$purchaseOrder, $shipment] = $this->createPickup();
        $expectedArrival = today()->addDay()->toDateString();

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson('/api/v1/integrations/fleet/supplier-pickups?per_page=25')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.delivery_id', $shipment->shipment_number)
            ->assertJsonPath('data.0.delivery_type', 'supplier_pickup')
            ->assertJsonPath('data.0.asn_number', $shipment->shipment_number)
            ->assertJsonPath('data.0.shipment_number', $shipment->shipment_number)
            ->assertJsonPath('data.0.purchase_order_number', $purchaseOrder->po_number)
            ->assertJsonPath('data.0.purchase_order.number', $purchaseOrder->po_number)
            ->assertJsonPath('data.0.status', 'ready_for_pickup')
            ->assertJsonPath('data.0.shipment_status', 'created')
            ->assertJsonPath('data.0.expected_arrival_date', $expectedArrival)
            ->assertJsonPath('data.0.expected_arrival', $expectedArrival)
            ->assertJsonPath('data.0.carrier', 'HIMS LOGISTICS')
            ->assertJsonPath('data.0.carrier_name', 'HIMS LOGISTICS')
            ->assertJsonPath('data.0.pickup.address', 'Synthetic Supplier Address')
            ->assertJsonPath('data.0.pickup.location', 'Synthetic Supplier Address')
            ->assertJsonPath('data.0.pickup.contact.name', 'Synthetic Contact')
            ->assertJsonPath('data.0.supplier.name', 'Synthetic Logistics Supplier')
            ->assertJsonPath('data.0.supplier.address', 'Synthetic Supplier Address')
            ->assertJsonPath('data.0.supplier.pickup_address', 'Synthetic Supplier Address')
            ->assertJsonPath('data.0.supplier.contact_name', 'Synthetic Contact')
            ->assertJsonPath('data.0.destination.facility', 'Central Hospital Receiving Dock')
            ->assertJsonPath('data.0.destination.location', 'Central Hospital Receiving Dock')
            ->assertJsonPath('data.0.destination.address', 'Central Hospital Receiving Dock')
            ->assertJsonPath('data.0.items.0.pickup_location', 'Synthetic Supplier Address')
            ->assertJsonPath('data.0.items.0.sku', 'TEST-PICKUP-001')
            ->assertJsonPath('data.0.items.0.quantity', 4)
            ->assertJsonPath('data.0.items.0.unit', 'box');

        $callbackPath = "/api/v1/integrations/fleet/supplier-pickups/{$shipment->shipment_number}/status";

        foreach (['out_for_delivery', 'arrived_at_dock'] as $skippedStatus) {
            $this->withHeader('X-API-Key', self::FLEET_KEY)
                ->patchJson($callbackPath, [
                    'status' => $skippedStatus,
                    'actual_delivery_date' => today()->toDateString(),
                    'package_condition' => 'good_order',
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('status');
        }

        $this->assertDatabaseHas('shipments', [
            'id' => $shipment->id,
            'status' => 'created',
        ]);

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->patchJson($callbackPath, [
                'status' => 'picked_up',
                'dispatch_date' => today()->toDateString(),
                'carrier_name' => 'Logistics2',
                'tracking_number' => 'TRACK-SYNTHETIC-01',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'picked_up')
            ->assertJsonPath('data.shipment_status', 'picked_up')
            ->assertJsonPath('unchanged', false);

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->patchJson($callbackPath, ['status' => 'picked_up'])
            ->assertOk()
            ->assertJsonPath('unchanged', true);

        foreach (['in_transit', 'out_for_delivery'] as $status) {
            $this->withHeader('X-API-Key', self::FLEET_KEY)
                ->patchJson($callbackPath, ['status' => $status])
                ->assertOk()
                ->assertJsonPath('data.status', $status);
        }

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->patchJson($callbackPath, ['status' => 'picked_up'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->patchJson($callbackPath, [
                'status' => 'arrived_at_dock',
                'actual_delivery_date' => today()->toDateString(),
                'package_condition' => 'good_order',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'arrived_at_dock');

        $this->assertDatabaseHas('shipments', [
            'id' => $shipment->id,
            'status' => 'arrived_at_dock',
        ]);
        $this->assertSame(today()->toDateString(), $shipment->fresh()->actual_delivery_date->toDateString());
        $this->assertDatabaseHas('chain_of_custody_logs', [
            'trackable_type' => $shipment->getMorphClass(),
            'trackable_id' => $shipment->id,
            'event_type' => 'dock_arrival',
            'verification_method' => 'fleet_integration',
        ]);

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson('/api/v1/integrations/fleet/supplier-pickups')
            ->assertOk()
            ->assertJsonPath('total', 0);

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson("/api/v1/integrations/fleet/supplier-pickups/{$shipment->shipment_number}")
            ->assertOk()
            ->assertJsonPath('data.status', 'arrived_at_dock')
            ->assertJsonPath('data.actual_delivery_date', today()->toDateString());
    }

    public function test_logistics2_can_report_direct_picked_up_to_arrived_at_dock_and_cold_chain_readings(): void
    {
        [, $shipment] = $this->createPickup('ASN-DIRECT-001', true);
        $callbackPath = "/api/v1/integrations/fleet/supplier-pickups/{$shipment->shipment_number}/status";

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->patchJson($callbackPath, [
                'status' => 'picked_up',
                'dispatch_date' => today()->subDay()->toDateString(),
                'carrier' => 'Logistics2 Direct Fleet',
                'driver_name' => 'Synthetic Driver',
                'vehicle_plate_number' => 'STG-1234',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'picked_up')
            ->assertJsonPath('data.carrier', 'Logistics2 Direct Fleet')
            ->assertJsonPath('data.driver_name', 'Synthetic Driver');

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->patchJson($callbackPath, [
                'status' => 'arrived_at_dock',
                'actual_delivery_date' => today()->subDays(2)->toDateString(),
                'package_condition' => 'seal_intact',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('actual_delivery_date');

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->patchJson($callbackPath, [
                'status' => 'arrived_at_dock',
                'actual_delivery_date' => today()->toDateString(),
                'package_condition' => 'seal_intact',
                'temp_min' => 9.5,
                'temp_max' => 4.0,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('temp_max');

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->patchJson($callbackPath, [
                'status' => 'arrived_at_dock',
                'actual_delivery_date' => today()->toDateString(),
                'package_condition' => 'seal_intact',
                'temp_min' => 1.5,
                'temp_max' => 9.2,
                'temp_logger_serial' => 'LOG-COLD-01',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'arrived_at_dock')
            ->assertJsonPath('data.is_cold_chain', true);

        $fresh = $shipment->fresh();
        $this->assertTrue($fresh->temp_excursion);
        $this->assertSame('LOG-COLD-01', $fresh->temp_logger_serial);
        $this->assertSame(2, ChainOfCustodyLog::where('trackable_id', $shipment->id)->count());
        $this->assertTrue(AuditLog::where('target_id', $shipment->id)->where('action', AuditAction::ShipmentArrivedDock->value)->exists());
    }

    public function test_supplier_pickup_endpoints_enforce_fleet_api_key_authentication(): void
    {
        [, $shipment] = $this->createPickup('ASN-AUTH-001');

        $this->getJson('/api/v1/integrations/fleet/supplier-pickups')->assertUnauthorized();
        $this->withHeader('X-API-Key', 'invalid-synthetic-key')
            ->patchJson("/api/v1/integrations/fleet/supplier-pickups/{$shipment->shipment_number}/status", ['status' => 'picked_up'])
            ->assertUnauthorized();

        config()->set('services.fleet.api_key_sha256', '');
        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson('/api/v1/integrations/fleet/supplier-pickups')
            ->assertServiceUnavailable();
    }

    private function createPickup(string $shipmentNumber = 'ASN-TEST-PICKUP-001', bool $isColdChain = false): array
    {
        $supplier = Supplier::create([
            'name' => 'Synthetic Logistics Supplier',
            'contact_person' => 'Synthetic Contact',
            'email' => $shipmentNumber.'@example.test',
            'phone' => '09000000000',
            'address' => 'Synthetic Supplier Address',
            'status' => 'active',
            'accreditation_status' => 'approved',
        ]);
        $item = InventoryItem::create([
            'name' => 'Synthetic Pickup Item',
            'sku' => 'TEST-PICKUP-001',
            'unit' => 'box',
            'status' => 'active',
        ]);
        $purchaseOrder = PurchaseOrder::create([
            'po_number' => 'PO-'.$shipmentNumber,
            'supplier_id' => $supplier->id,
            'item_id' => $item->id,
            'quantity' => 4,
            'status' => 'acknowledged',
            'requested_at' => now(),
        ]);
        $line = PurchaseOrderLine::create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item->id,
            'line_number' => 1,
            'ordered_quantity' => 4,
            'received_quantity' => 0,
            'unit_price' => 10,
            'total_line_amount' => 40,
            'purchase_unit' => 'box',
        ]);
        $shipment = Shipment::create([
            'shipment_number' => $shipmentNumber,
            'purchase_order_id' => $purchaseOrder->id,
            'supplier_id' => $supplier->id,
            'pickup_location_type' => 'supplier_address',
            'pickup_location_name' => 'Synthetic Supplier Address',
            'origin_address' => $supplier->address,
            'pickup_contact_name' => $supplier->contact_person,
            'pickup_contact_number' => $supplier->phone,
            'carrier_name' => 'HIMS LOGISTICS',
            'destination_facility' => 'Central Hospital Receiving Dock',
            'estimated_delivery_date' => today()->addDay()->toDateString(),
            'is_cold_chain' => $isColdChain,
            'status' => 'created',
        ]);
        ShipmentLineItem::create([
            'shipment_id' => $shipment->id,
            'po_line_id' => $line->id,
            'quantity' => 4,
            'lot_number' => 'LOT-SYNTHETIC-01',
            'expiry_date' => today()->addYear()->toDateString(),
        ]);

        return [$purchaseOrder, $shipment];
    }
}
