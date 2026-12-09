<?php

namespace Tests\Feature;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\ItemPriority;
use App\Enums\MovementType;
use App\Models\AuditLog;
use App\Models\InventoryItem;
use App\Models\ItemBatch;
use App\Models\ItemStockLevel;
use App\Models\StockAlert;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ItemPriorityAndExpiryFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_create_and_update_item_priority_with_audit_trail_while_viewer_is_forbidden(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $viewer = User::factory()->create();

        $this->actingAs($manager)
            ->post(route('inventory.items.store'), [
                'name' => 'Epinephrine 1mg/mL Ampoule',
                'sku' => 'MED-EPI-1MG',
                'unit' => 'ampoule',
                'priority_level' => ItemPriority::High->value,
                'reorder_level' => 50,
                'is_batch_tracked' => true,
                'is_expiry_tracked' => true,
            ])
            ->assertRedirect(route('inventory.items'));

        $item = InventoryItem::where('sku', 'MED-EPI-1MG')->firstOrFail();
        $this->assertSame(ItemPriority::High, $item->priority_level);

        $createdAudit = AuditLog::where('action', AuditAction::CreatedInventoryItem->value)->latest('id')->firstOrFail();
        $this->assertSame('high', $createdAudit->new_values['priority_level']);

        // Viewer cannot change item priority
        $this->actingAs($viewer)
            ->patchJson(route('inventory.items.priority', $item), [
                'priority_level' => ItemPriority::Low->value,
            ])
            ->assertForbidden();

        $this->assertSame(ItemPriority::High, $item->fresh()->priority_level);

        // Manager can update priority via JSON endpoint (used by Stock Alerts modal)
        $this->actingAs($manager)
            ->patchJson(route('inventory.items.priority', $item), [
                'priority_level' => ItemPriority::Medium->value,
            ])
            ->assertOk()
            ->assertJsonPath('item.priority_level', 'medium')
            ->assertJsonPath('item.priority_weight', 2);

        $this->assertSame(ItemPriority::Medium, $item->fresh()->priority_level);

        $updatedAudit = AuditLog::where('action', AuditAction::UpdatedInventoryItem->value)->latest('id')->firstOrFail();
        $this->assertSame(['priority_level' => 'high'], $updatedAudit->old_values);
        $this->assertSame(['priority_level' => 'medium'], $updatedAudit->new_values);
    }

    public function test_same_high_priority_items_rank_by_average_before_stock_severity_and_history(): void
    {
        $manager = User::factory()->inventoryManager()->create();
        $location = StorageLocation::create([
            'name' => 'Central Pharmacy',
            'code' => 'PHARM-01',
            'status' => 'active',
        ]);

        // All three items are High priority. Historical alerts and current stock
        // must not override a higher average within that priority.
        $frequentStockoutMed = InventoryItem::create([
            'name' => 'Zeolite Emergency Vial',
            'sku' => 'HIGH-FREQ-OUT',
            'unit' => 'vial',
            'priority_level' => ItemPriority::High->value,
            'quantity_on_hand' => 0,
            'reorder_level' => 40,
            'status' => 'active',
        ]);

        $fastMovingMed = InventoryItem::create([
            'name' => 'Amoxicillin 500mg Capsule',
            'sku' => 'HIGH-FAST-MOVE',
            'unit' => 'capsule',
            'priority_level' => ItemPriority::High->value,
            'quantity_on_hand' => 10,
            'reorder_level' => 40,
            'status' => 'active',
        ]);

        $slowerHighMed = InventoryItem::create([
            'name' => 'Backup Saline 500mL',
            'sku' => 'HIGH-SLOW-MOVE',
            'unit' => 'bottle',
            'priority_level' => ItemPriority::High->value,
            'quantity_on_hand' => 10,
            'reorder_level' => 40,
            'status' => 'active',
        ]);

        $mediumMed = InventoryItem::create([
            'name' => 'Cotton Balls Pack',
            'sku' => 'MED-COTTON',
            'unit' => 'pack',
            'priority_level' => ItemPriority::Medium->value,
            'quantity_on_hand' => 5,
            'reorder_level' => 40,
            'status' => 'active',
        ]);

        // Historical stockout records: Zeolite ran out 3 times; Amoxicillin & Backup Saline ran out 1 time each; Cotton ran out 5 times (but Medium priority)
        $this->seedResolvedStockouts($frequentStockoutMed, 3);
        $this->seedResolvedStockouts($fastMovingMed, 1);
        $this->seedResolvedStockouts($slowerHighMed, 1);
        $this->seedResolvedStockouts($mediumMed, 5);

        // Between Amoxicillin and Backup Saline (tied at High priority + 1 stockout record), Amoxicillin has much higher 90-day ward consumption (180 vs 25)
        StockMovement::create([
            'item_id' => $fastMovingMed->id,
            'movement_type' => MovementType::Issuance,
            'quantity' => 180,
            'from_location_id' => $location->id,
            'moved_at' => now()->subDays(10),
        ]);
        StockMovement::create([
            'item_id' => $slowerHighMed->id,
            'movement_type' => MovementType::Issuance,
            'quantity' => 25,
            'from_location_id' => $location->id,
            'moved_at' => now()->subDays(10),
        ]);

        $response = $this->actingAs($manager)
            ->get(route('inventory.items', ['rotation' => 'restock_priority']))
            ->assertOk()
            ->assertSee('No recorded consumption');

        $orderedSkus = collect($response->viewData('items')->items())->pluck('sku')->all();

        $this->assertSame([
            'HIGH-FAST-MOVE',
            'HIGH-SLOW-MOVE',
            'HIGH-FREQ-OUT',
            'MED-COTTON',
        ], $orderedSkus);

        // Verify API resource exposes priority and depletion history metrics for Stock Alerts
        $apiResponse = $this->actingAs($manager)
            ->getJson('/api/v1/inventory-items?per_page=100')
            ->assertOk();

        $apiItems = collect($apiResponse->json('data'))->keyBy('sku');
        $this->assertSame('high', $apiItems['HIGH-FREQ-OUT']['priority_level']);
        $this->assertSame(3, $apiItems['HIGH-FREQ-OUT']['stockout_history_count']);
        $this->assertSame(180, $apiItems['HIGH-FAST-MOVE']['consumed_units_90d']);
        $this->assertSame(2, $apiItems['HIGH-FAST-MOVE']['average_consumption_units_per_day_90d']);
        $this->assertSame('No recorded consumption', $apiItems['HIGH-FREQ-OUT']['average_consumption_label']);
        $this->assertStringContainsString('1x stockout record', (string) $apiItems['HIGH-FAST-MOVE']['depletion_summary']);
    }

    public function test_average_uses_last_90_calendar_days_only_and_excludes_non_consumption_movements(): void
    {
        Carbon::setTestNow('2026-12-09 09:00:00');
        $manager = User::factory()->inventoryManager()->create();
        $item = InventoryItem::create([
            'name' => 'Daily Ward Supply', 'sku' => 'AVG-WARD', 'unit' => 'unit',
            'priority_level' => ItemPriority::High->value, 'status' => 'active',
        ]);
        $location = StorageLocation::create(['name' => 'Ward Store', 'code' => 'WARD-AVG', 'status' => 'active']);

        foreach ([
            [MovementType::StockOut, 90, today()->subDays(89)->startOfDay()],
            [MovementType::Issuance, 180, now()],
            [MovementType::StockOut, 900, today()->subDays(90)->endOfDay()],
            [MovementType::Issuance, 900, now()->addMinute()],
            [MovementType::Transfer, 900, now()],
            [MovementType::Adjustment, 900, now()],
            [MovementType::Disposal, 900, now()],
            [MovementType::StockIn, 900, now()],
            [MovementType::DepartmentReturn, 900, now()],
            [MovementType::ReturnToSupplier, 900, now()],
        ] as [$type, $quantity, $movedAt]) {
            StockMovement::create([
                'item_id' => $item->id, 'movement_type' => $type,
                'quantity' => $quantity, 'from_location_id' => $location->id,
                'moved_at' => $movedAt,
            ]);
        }

        $response = $this->actingAs($manager)->get(route('inventory.items'))
            ->assertOk()->assertSee('Average consumption (units/day, last 90 days)')
            ->assertSee('3.00 unit/day');
        $this->assertSame(3.0, $response->viewData('items')->first()->averageConsumptionPerDay());
        $this->actingAs($manager)->getJson('/api/v1/inventory-items/'.$item->id)
            ->assertOk()->assertJsonPath('data.average_consumption_units_per_day_90d', 3);

        StockMovement::create([
            'item_id' => $item->id, 'movement_type' => MovementType::Issuance,
            'quantity' => 90, 'from_location_id' => $location->id, 'moved_at' => now(),
        ]);
        $this->actingAs($manager)->getJson('/api/v1/inventory-items/'.$item->id)
            ->assertOk()->assertJsonPath('data.average_consumption_units_per_day_90d', 4);
    }

    public function test_expiration_filter_orders_items_from_nearest_to_furthest_expiration_date(): void
    {
        Carbon::setTestNow('2026-12-08 09:00:00');

        $manager = User::factory()->inventoryManager()->create();
        $location = StorageLocation::create([
            'name' => 'Main Medical Store',
            'code' => 'MAIN-MED',
            'status' => 'active',
        ]);

        $farItem = $this->createStockedExpiryItem('Far Expiry Item', 'EXP-FAR-180', $location, today()->addDays(180));
        $nearItem = $this->createStockedExpiryItem('Nearest Expiry Item', 'EXP-NEAR-12', $location, today()->addDays(12));
        $midItem = $this->createStockedExpiryItem('Middle Expiry Item', 'EXP-MID-60', $location, today()->addDays(60));
        InventoryItem::create([
            'name' => 'Undated Supply Item',
            'sku' => 'NO-EXP-ITEM',
            'unit' => 'box',
            'quantity_on_hand' => 50,
            'reorder_level' => 10,
            'is_batch_tracked' => false,
            'is_expiry_tracked' => false,
            'status' => 'active',
        ]);

        // 1. All items with expiration dates, automatically ordered nearest -> furthest
        $allDatedResponse = $this->actingAs($manager)
            ->get(route('inventory.items', ['expiry' => 'has_expiry']))
            ->assertOk();

        $this->assertSame(
            [$nearItem->sku, $midItem->sku, $farItem->sku],
            collect($allDatedResponse->viewData('items')->items())->pluck('sku')->all(),
        );

        // 2. Expiring within 1-90 days window, ordered nearest -> furthest
        $expiring90Response = $this->actingAs($manager)
            ->get(route('inventory.items', ['expiry' => 'expiring_90']))
            ->assertOk();

        $this->assertSame(
            [$nearItem->sku, $midItem->sku],
            collect($expiring90Response->viewData('items')->items())->pluck('sku')->all(),
        );
    }

    private function seedResolvedStockouts(InventoryItem $item, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            StockAlert::create([
                'item_id' => $item->id,
                'type' => AlertType::OutOfStock,
                'severity' => AlertSeverity::Critical,
                'status' => AlertStatus::Resolved,
                'threshold_value' => $item->reorder_level,
                'current_value' => 0,
                'message' => "{$item->name} ran out of stock.",
                'resolved_at' => now()->subDays($i + 1),
            ]);
        }
    }

    private function createStockedExpiryItem(string $name, string $sku, StorageLocation $location, Carbon $expiryDate): InventoryItem
    {
        $item = InventoryItem::create([
            'name' => $name,
            'sku' => $sku,
            'unit' => 'vial',
            'quantity_on_hand' => 25,
            'reorder_level' => 10,
            'is_batch_tracked' => true,
            'is_expiry_tracked' => true,
            'status' => 'active',
        ]);

        $batch = ItemBatch::create([
            'item_id' => $item->id,
            'batch_number' => 'LOT-'.$sku,
            'expiry_date' => $expiryDate,
            'received_at' => today()->subDays(15),
            'initial_quantity' => 25,
            'status' => 'active',
        ]);

        ItemStockLevel::create([
            'item_id' => $item->id,
            'storage_location_id' => $location->id,
            'item_batch_id' => $batch->id,
            'quantity' => 25,
            'reserved_quantity' => 0,
        ]);

        return $item;
    }
}
