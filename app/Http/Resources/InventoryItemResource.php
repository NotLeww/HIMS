<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use Illuminate\Http\Resources\Json\JsonResource;

class InventoryItemResource extends JsonResource
{
    public function toArray($request)
    {
        $stockedBatches = $this->relationLoaded('batches')
            ? $this->batches->filter(fn ($batch): bool => (int) $batch->stockLevels->sum('quantity') > 0)
            : collect();
        $fifoBatch = $stockedBatches
            ->sortBy(fn ($batch): int => ($batch->received_at ?? $batch->created_at)?->getTimestamp() ?? PHP_INT_MAX)
            ->first();
        $expiryBatches = $stockedBatches
            ->map(function ($batch): array {
                $quantity = (int) $batch->stockLevels->sum('quantity');

                return [
                    'batch_id' => $batch->id,
                    'batch_number' => $batch->batch_number,
                    'lot_number' => $batch->lot_number,
                    'quantity_on_hand' => $quantity,
                    'expiry_date' => $batch->expiry_date?->toDateString(),
                    'fifo_date' => ($batch->received_at ?? $batch->created_at)?->toDateString(),
                    'days_remaining' => $batch->daysUntilExpiry(),
                    'expiry_status' => $batch->expiryClassification(),
                    'expiry_status_label' => $batch->expiryStatusLabel(),
                ];
            })
            ->filter(fn (array $batch): bool => $batch['expiry_date'] !== null)
            ->sortBy('days_remaining')
            ->values();

        $priority = $this->effectivePriority();
        $earliestStockedExpiry = $expiryBatches->first()['expiry_date'] ?? null;

        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'barcode_value' => $this->barcode_value,
            'gtin' => $this->gtin,
            'name' => $this->name,
            'generic_name' => $this->generic_name,
            'category' => $this->category,
            'unit' => $this->unit,
            'priority_level' => $priority->value,
            'priority_label' => $priority->shortLabel(),
            'priority_weight' => $priority->weight(),
            'stockout_history_count' => (int) ($this->stockout_history_count ?? 0),
            'low_stock_history_count' => (int) ($this->low_stock_history_count ?? 0),
            'consumed_units_90d' => (int) ($this->consumed_units_90d ?? 0),
            'consumption_events_90d' => (int) ($this->consumption_events_90d ?? 0),
            'average_consumption_units_per_day_90d' => $this->averageConsumptionPerDay(),
            'average_consumption_label' => $this->averageConsumptionLabel(),
            'depletion_summary' => $this->depletionHistorySummary(),
            'is_batch_tracked' => $this->is_batch_tracked,
            'is_serial_tracked' => $this->is_serial_tracked,
            'is_expiry_tracked' => $this->is_expiry_tracked,
            'storage_classification' => $this->storage_classification,
            'temperature_classification' => $this->temperature_classification,
            'pick_face_minimum' => $this->pick_face_minimum,
            'pick_face_maximum' => $this->pick_face_maximum,
            'quantity_on_hand' => $this->quantity_on_hand,
            'reserved_quantity' => $this->reserved_quantity,
            'reorder_level' => $this->reorder_level,
            $this->mergeWhen($request->user()?->can(Permission::ViewProcurementSensitiveData->value), [
                'unit_cost' => $this->unit_cost,
                'total_value' => $this->total_value,
            ]),
            $this->mergeWhen($request->user()?->can(Permission::ViewSuppliers->value), [
                'supplier_id' => $this->supplier_id,
                'supplier' => $this->relationLoaded('supplier') && $this->supplier ? [
                    'id' => $this->supplier->id,
                    'name' => $this->supplier->name,
                ] : null,
            ]),
            'warehouse_name' => $this->warehouse_name,
            'batch_number' => $this->batch_number,
            'expiry_date' => optional($this->expiry_date)->toDateString(),
            'next_expiry_date' => $earliestStockedExpiry ?? optional($this->expiry_date)->toDateString(),
            'fifo_date' => ($fifoBatch?->received_at ?? $fifoBatch?->created_at)?->toDateString(),
            'expiry_batches' => $expiryBatches,
            // `status` is the item's lifecycle; the stock condition is derived
            // from the quantities so an API consumer sees the same state the
            // catalogue and the reports render.
            'status' => $this->status,
            'stock_status' => $this->stockStatus(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
