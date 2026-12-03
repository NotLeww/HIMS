<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\MaterialRequisition;
use App\Models\MaterialRequisitionLine;
use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FleetDeliveryApiTest extends TestCase
{
    use RefreshDatabase;

    private const FLEET_KEY = 'synthetic-fleet-integration-key-for-tests';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.fleet.api_key_sha256', hash('sha256', self::FLEET_KEY));
    }

    public function test_fleet_can_read_only_issued_unacknowledged_deliveries(): void
    {
        $item = InventoryItem::create([
            'name' => 'Synthetic Medical Supply',
            'sku' => 'TEST-FLEET-001',
            'unit' => 'piece',
            'status' => 'active',
        ]);
        $building = StorageLocation::create([
            'name' => 'Hospital Building A',
            'code' => 'TEST-FLEET-BUILDING-A',
            'status' => 'active',
        ]);
        $location = StorageLocation::create([
            'name' => 'Test Dispatch Shelf',
            'code' => 'TEST-FLEET-PICKUP',
            'parent_id' => $building->id,
            'status' => 'active',
        ]);

        $available = $this->createRequisition('MR-TEST-AVAILABLE', 'issued', destinationLocation: 'Main Building, 3rd Floor, Ward destination point');
        MaterialRequisitionLine::create([
            'material_requisition_id' => $available->id,
            'item_id' => $item->id,
            'storage_location_id' => $location->id,
            'requested_quantity' => 5,
            'issued_quantity' => 3,
            'line_status' => 'partially_issued',
        ]);

        $acknowledged = $this->createRequisition(
            'MR-TEST-ACKNOWLEDGED',
            'acknowledged',
            now(),
            destinationLocation: 'Satellite Clinic Receiving Desk',
            destinationAddress: '123 Off-Site Clinic Road, Caloocan City',
        );
        MaterialRequisitionLine::create([
            'material_requisition_id' => $acknowledged->id,
            'item_id' => $item->id,
            'requested_quantity' => 1,
            'issued_quantity' => 1,
            'line_status' => 'issued',
        ]);

        $this->createRequisition('MR-TEST-PICKING', 'picking');

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson('/api/v1/integrations/fleet/deliveries')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.delivery_id', 'MR-TEST-AVAILABLE')
            ->assertJsonPath('data.0.status', 'ready_for_scheduling')
            ->assertJsonPath('data.0.department', 'Laboratory')
            ->assertJsonPath('data.0.destination.location', 'Main Building, 3rd Floor, Ward destination point')
            ->assertJsonPath('data.0.destination.address', 'Main Building, 3rd Floor, Ward destination point')
            ->assertJsonPath('data.0.items.0.sku', 'TEST-FLEET-001')
            ->assertJsonPath('data.0.items.0.quantity', 3)
            ->assertJsonPath('data.0.items.0.pickup_location', 'Hospital Building A / Test Dispatch Shelf')
            ->assertJsonMissingPath('data.0.justification');

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson('/api/v1/integrations/fleet/deliveries/MR-TEST-ACKNOWLEDGED')
            ->assertOk()
            ->assertJsonPath('data.delivery_id', 'MR-TEST-ACKNOWLEDGED')
            ->assertJsonPath('data.status', 'department_acknowledged')
            ->assertJsonPath('data.supply_status', 'acknowledged')
            ->assertJsonPath('data.destination.location', 'Satellite Clinic Receiving Desk')
            ->assertJsonPath('data.destination.address', '123 Off-Site Clinic Road, Caloocan City')
            ->assertJsonPath('data.destination.contact.name', 'Synthetic Receiving Contact')
            ->assertJsonPath('data.destination.contact.phone', '09170000001')
            ->assertJsonPath('data.destination.contact.role', 'delivery_recipient')
            ->assertJsonPath('data.delivery_time_window', null);

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson('/api/v1/integrations/fleet/deliveries/MR-TEST-PICKING')
            ->assertNotFound();
    }

    public function test_fleet_endpoint_rejects_missing_or_invalid_api_keys(): void
    {
        $this->getJson('/api/v1/integrations/fleet/deliveries')->assertUnauthorized();

        $this->withHeader('X-API-Key', 'incorrect-synthetic-key')
            ->getJson('/api/v1/integrations/fleet/deliveries')
            ->assertUnauthorized();
    }

    public function test_fleet_endpoint_fails_closed_when_no_key_is_configured(): void
    {
        config()->set('services.fleet.api_key_sha256', null);

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson('/api/v1/integrations/fleet/deliveries')
            ->assertServiceUnavailable();
    }

    public function test_authorized_staff_can_fetch_live_fleet_transport_status_without_mutating_acknowledgment(): void
    {
        $requisition = $this->createRequisition('MR-TEST-FLEET-LIVE', 'issued');
        config()->set('services.fleet.transport_status_base_url', 'https://fleet.example.test');
        config()->set('services.fleet.transport_status_api_key', 'synthetic-transport-read-key');

        Http::fake([
            'https://fleet.example.test/api/v1/integrations/deliveries/MR-TEST-FLEET-LIVE/transport-status' => Http::response([
                'data' => [
                    'delivery_id' => 'MR-TEST-FLEET-LIVE',
                    'reservation_number' => 'RES-2026-001',
                    'reservation_status' => 'approved',
                    'dispatch_number' => 'DSP-2026-009',
                    'dispatch_status' => 'dispatched',
                    'transport_status' => 'en_route',
                    'delivery_proof_status' => 'pending',
                    'timestamps' => [
                        'dispatched_at' => '2026-12-02T14:00:00Z',
                    ],
                ],
            ], 200),
        ]);

        // Guests cannot query the internal transport-status proxy route.
        $this->getJson(route('inventory.requisitions.fleet-transport-status', $requisition))
            ->assertUnauthorized();

        $staff = User::factory()->inventoryManager()->create();
        $this->actingAs($staff)
            ->getJson(route('inventory.requisitions.fleet-transport-status', $requisition))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('state', 'ok')
            ->assertJsonPath('data.delivery_id', 'MR-TEST-FLEET-LIVE')
            ->assertJsonPath('data.reservation_number', 'RES-2026-001')
            ->assertJsonPath('data.dispatch_number', 'DSP-2026-009')
            ->assertJsonPath('data.transport_status', 'en_route')
            ->assertJsonPath('data.delivery_proof_status', 'pending')
            ->assertJsonPath('data.timestamps.dispatched_at', '2026-12-02T14:00:00Z');

        // Verify department acknowledgment remains untouched in LOG 1.
        $this->assertNull($requisition->fresh()->acknowledged_at);
        $this->assertSame('issued', $requisition->fresh()->status);

        Http::assertSent(fn ($request) => $request->hasHeader('X-API-Key', 'synthetic-transport-read-key')
            && $request->url() === 'https://fleet.example.test/api/v1/integrations/deliveries/MR-TEST-FLEET-LIVE/transport-status');
    }

    public function test_fleet_transport_status_handles_unconfigured_and_404_gracefully(): void
    {
        $requisition = $this->createRequisition('MR-TEST-FLEET-404', 'issued');
        $staff = User::factory()->inventoryManager()->create();

        config()->set('services.fleet.transport_status_api_key', '');
        $this->actingAs($staff)
            ->getJson(route('inventory.requisitions.fleet-transport-status', $requisition))
            ->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonPath('state', 'unconfigured');

        config()->set('services.fleet.transport_status_base_url', 'https://fleet.example.test');
        config()->set('services.fleet.transport_status_api_key', 'synthetic-transport-read-key');
        Http::fake([
            'https://fleet.example.test/api/v1/integrations/deliveries/MR-TEST-FLEET-404/transport-status' => Http::response(['message' => 'Not found'], 404),
        ]);

        $this->actingAs($staff)
            ->getJson(route('inventory.requisitions.fleet-transport-status', $requisition))
            ->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonPath('state', 'not_found');
    }

    public function test_scheduled_fleet_transport_sync_command_caches_status_for_issued_fleet_deliveries(): void
    {
        $requisition = $this->createRequisition('MR-TEST-FLEET-CRON', 'issued');
        config()->set('services.fleet.transport_status_base_url', 'https://fleet.example.test');
        config()->set('services.fleet.transport_status_api_key', 'synthetic-transport-read-key');

        Http::fake([
            'https://fleet.example.test/api/v1/integrations/deliveries/MR-TEST-FLEET-CRON/transport-status' => Http::response([
                'reservation_status' => 'Completed',
                'trip_status' => 'Completed',
                'transport_status' => 'completed',
                'delivery_proof_status' => 'recorded',
            ], 200),
        ]);

        $this->artisan('fleet:sync-transport-status')->assertSuccessful();

        $cached = app(\App\Services\Logistics\FleetTransportStatusService::class)->cached($requisition);
        $this->assertNotNull($cached);
        $this->assertTrue($cached['available']);
        $this->assertSame('Completed', $cached['data']['trip_status']);
        $this->assertSame('completed', $cached['data']['transport_status']);
        $this->assertSame('recorded', $cached['data']['delivery_proof_status']);
        $this->assertNull($requisition->fresh()->acknowledged_at);
    }

    private function createRequisition(
        string $number,
        string $status,
        mixed $acknowledgedAt = null,
        string $destinationLocation = 'Main Building / 2nd Floor / Laboratory Desk',
        ?string $destinationAddress = null,
    ): MaterialRequisition {
        return MaterialRequisition::create([
            'requisition_number' => $number,
            'requesting_user_id' => User::factory()->create([
                'name' => 'Synthetic Requisition Contact',
                'phone' => fake()->unique()->numerify('09#########'),
            ])->id,
            'department' => 'Laboratory',
            'required_date' => today()->addDay(),
            'delivery_method' => 'fleet',
            'destination_location' => $destinationLocation,
            'destination_address' => $destinationAddress,
            'delivery_contact_name' => 'Synthetic Receiving Contact',
            'delivery_contact_phone' => '09170000001',
            'status' => $status,
            'urgency' => 'routine',
            'issued_at' => now(),
            'acknowledged_at' => $acknowledgedAt,
            'justification' => 'Synthetic test data only',
        ]);
    }
}
