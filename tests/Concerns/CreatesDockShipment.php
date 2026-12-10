<?php

namespace Tests\Concerns;

use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\ShipmentLineItem;

trait CreatesDockShipment
{
    protected function ensureDockShipment(PurchaseOrder $purchaseOrder, ?int $shipmentLineQuantity = null): Shipment
    {
        $purchaseOrder->loadMissing(['supplier', 'lines']);

        $shipment = $purchaseOrder->shipments()->firstOrCreate(
            ['shipment_number' => 'TEST-PO-SHIPMENT-'.$purchaseOrder->id],
            [
                'supplier_id' => $purchaseOrder->supplier_id,
                'pickup_location_type' => 'supplier_address',
                'pickup_location_name' => $purchaseOrder->supplier->name.' - Registered Address',
                'origin_address' => $purchaseOrder->supplier->address,
                'destination_facility' => 'Hospital Receiving Dock',
                'carrier_name' => 'Test Carrier',
                'status' => 'arrived_at_dock',
            ],
        );

        foreach ($purchaseOrder->lines as $line) {
            ShipmentLineItem::firstOrCreate(
                ['shipment_id' => $shipment->id, 'po_line_id' => $line->id],
                ['quantity' => $shipmentLineQuantity ?? $line->ordered_quantity],
            );
        }

        return $shipment;
    }
}
