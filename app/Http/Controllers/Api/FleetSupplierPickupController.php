<?php

namespace App\Http\Controllers\Api;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\ChainOfCustodyLog;
use App\Models\Shipment;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FleetSupplierPickupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $shipments = Shipment::query()
            ->whereIn('status', ['created', 'picked_up', 'in_transit', 'out_for_delivery'])
            ->whereNotNull('purchase_order_id')
            ->with(['purchaseOrder:id,po_number', 'supplier:id,name,address,delivery_address,contact_person,phone', 'lines.purchaseOrderLine.item:id,sku,name,unit'])
            ->orderBy('created_at')->orderBy('id')
            ->paginate((int) ($data['per_page'] ?? 25));

        $shipments->getCollection()->transform(fn (Shipment $shipment): array => $this->payload($shipment));

        return response()->json($shipments);
    }

    public function show(string $shipmentNumber): JsonResponse
    {
        return response()->json(['data' => $this->payload($this->findShipment($shipmentNumber))]);
    }

    public function updateStatus(Request $request, string $shipmentNumber, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:picked_up,in_transit,out_for_delivery,arrived_at_dock'],
            'carrier_name' => ['nullable', 'string', 'max:150'],
            'carrier' => ['nullable', 'string', 'max:150'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'waybill_number' => ['nullable', 'string', 'max:100'],
            'vehicle_plate_number' => ['nullable', 'string', 'max:50'],
            'driver_name' => ['nullable', 'string', 'max:150'],
            'driver_contact' => ['nullable', 'string', 'max:50'],
            'dispatch_date' => ['nullable', 'date', 'before_or_equal:today'],
            'actual_delivery_date' => ['required_if:status,arrived_at_dock', 'nullable', 'date', 'before_or_equal:today'],
            'package_condition' => ['required_if:status,arrived_at_dock', 'nullable', 'in:good_order,damaged_packaging,tampered_seal,seal_intact'],
            'temp_min' => ['nullable', 'numeric', 'between:-50,100'],
            'temp_max' => ['nullable', 'numeric', 'between:-50,100'],
            'temp_logger_serial' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if (isset($data['temp_min'], $data['temp_max']) && (float) $data['temp_max'] < (float) $data['temp_min']) {
            throw ValidationException::withMessages([
                'temp_max' => 'The maximum temperature must be greater than or equal to the minimum temperature.',
            ]);
        }

        $result = DB::transaction(function () use ($shipmentNumber, $data, $audit): array {
            $shipment = Shipment::query()->where('shipment_number', $shipmentNumber)->lockForUpdate()->firstOrFail();
            if (! $shipment->purchase_order_id) {
                throw ValidationException::withMessages(['shipment' => 'This endpoint only accepts purchase-order supplier pickups.']);
            }
            if ($shipment->status === $data['status']) {
                return ['shipment' => $this->findShipment($shipmentNumber), 'unchanged' => true];
            }

            $allowedTransitions = [
                'created' => ['picked_up'],
                'picked_up' => ['in_transit', 'out_for_delivery', 'arrived_at_dock'],
                'in_transit' => ['out_for_delivery', 'arrived_at_dock'],
                'out_for_delivery' => ['arrived_at_dock'],
            ];
            if (! in_array($data['status'], $allowedTransitions[$shipment->status] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => "Shipment cannot move from {$shipment->status} to {$data['status']}; report picked_up first and advance Logistics2 milestones in forward order.",
                ]);
            }

            $effectiveDispatchDate = isset($data['dispatch_date'])
                ? Carbon::parse($data['dispatch_date'])->startOfDay()
                : $shipment->dispatch_date?->copy()->startOfDay();
            if ($data['status'] === 'arrived_at_dock'
                && $effectiveDispatchDate
                && Carbon::parse($data['actual_delivery_date'])->startOfDay()->lt($effectiveDispatchDate)) {
                throw ValidationException::withMessages([
                    'actual_delivery_date' => 'The actual delivery date must be on or after the dispatch date.',
                ]);
            }

            $oldStatus = $shipment->status;
            $updates = ['status' => $data['status']];
            $carrierName = $data['carrier_name'] ?? $data['carrier'] ?? null;
            if (filled($carrierName)) {
                $updates['carrier_name'] = trim((string) $carrierName);
            }
            foreach (['tracking_number', 'waybill_number', 'vehicle_plate_number', 'driver_name', 'driver_contact'] as $field) {
                if (filled($data[$field] ?? null)) {
                    $updates[$field] = trim($data[$field]);
                }
            }
            if ($data['status'] === 'picked_up') {
                $updates['dispatch_date'] = $data['dispatch_date'] ?? today()->toDateString();
            }
            if ($data['status'] === 'arrived_at_dock') {
                $updates['actual_delivery_date'] = $data['actual_delivery_date'];
                $updates['temp_min'] = $data['temp_min'] ?? null;
                $updates['temp_max'] = $data['temp_max'] ?? null;
                $updates['temp_logger_serial'] = $data['temp_logger_serial'] ?? $shipment->temp_logger_serial;
                $updates['temp_excursion'] = $shipment->is_cold_chain && (($data['temp_min'] ?? 2) < 2 || ($data['temp_max'] ?? 8) > 8);
            }
            if (filled($data['notes'] ?? null)) {
                $updates['notes'] = trim(implode("\n", array_filter([$shipment->notes, 'Logistics2: '.$data['notes']])));
            }
            $shipment->update($updates);

            $event = match ($data['status']) {
                'picked_up' => 'supplier_pickup',
                'in_transit' => 'shipment_in_transit',
                'out_for_delivery' => 'out_for_delivery',
                default => 'dock_arrival',
            };
            ChainOfCustodyLog::create([
                'custody_number' => 'COC-'.now()->format('Ym').'-'.Str::upper(Str::random(6)),
                'trackable_type' => $shipment->getMorphClass(),
                'trackable_id' => $shipment->id,
                'event_type' => $event,
                'releasing_party_name' => $data['status'] === 'picked_up' ? $shipment->supplier?->name : $shipment->carrier_name,
                'receiving_party_name' => $data['status'] === 'picked_up' ? ($shipment->driver_name ?? $shipment->carrier_name) : 'Central Hospital Receiving Dock',
                'transferred_at' => now(),
                'origin_location' => $data['status'] === 'picked_up' ? ($shipment->pickup_location_name ?? $shipment->origin_address) : $shipment->carrier_name,
                'destination_location' => $shipment->destination_facility,
                'package_condition' => $data['package_condition'] ?? null,
                'verification_method' => 'fleet_integration',
                'notes' => 'Logistics2 reported shipment status '.$data['status'].'.',
            ]);

            $action = match ($data['status']) {
                'picked_up' => AuditAction::ShipmentDispatched,
                'arrived_at_dock' => AuditAction::ShipmentArrivedDock,
                default => AuditAction::UpdatedShipmentStatus,
            };
            $audit->record(
                action: $action,
                target: $shipment,
                description: "Logistics2 updated supplier shipment {$shipment->shipment_number} from {$oldStatus} to {$data['status']}.",
                targetName: $shipment->shipment_number,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => $data['status'], 'carrier_name' => $shipment->carrier_name, 'tracking_number' => $shipment->tracking_number],
                source: 'fleet_integration',
            );

            return ['shipment' => $this->findShipment($shipmentNumber), 'unchanged' => false];
        });

        return response()->json(['data' => $this->payload($result['shipment']), 'unchanged' => $result['unchanged']]);
    }

    private function findShipment(string $shipmentNumber): Shipment
    {
        return Shipment::query()->where('shipment_number', $shipmentNumber)->whereNotNull('purchase_order_id')
            ->with(['purchaseOrder:id,po_number', 'supplier:id,name,address,delivery_address,contact_person,phone', 'lines.purchaseOrderLine.item:id,sku,name,unit'])
            ->firstOrFail();
    }

    private function payload(Shipment $shipment): array
    {
        $poNumber = $shipment->purchaseOrder?->po_number;
        $expectedArrival = $shipment->estimated_delivery_date?->toDateString();
        $pickupAddress = filled($shipment->origin_address)
            ? $shipment->origin_address
            : ($shipment->supplier?->address ?: $shipment->supplier?->delivery_address);
        $pickupLocation = filled($shipment->pickup_location_name)
            ? $shipment->pickup_location_name
            : $pickupAddress;
        $contactName = $shipment->pickup_contact_name ?? $shipment->supplier?->contact_person;
        $contactPhone = $shipment->pickup_contact_number ?? $shipment->supplier?->phone;

        return [
            'delivery_id' => $shipment->shipment_number,
            'delivery_type' => 'supplier_pickup',
            'asn_number' => $shipment->shipment_number,
            'shipment_number' => $shipment->shipment_number,
            'purchase_order_number' => $poNumber,
            'purchase_order' => ['number' => $poNumber],
            'status' => $shipment->status === 'created' ? 'ready_for_pickup' : $shipment->status,
            'shipment_status' => $shipment->status,
            'expected_arrival_date' => $expectedArrival,
            'expected_arrival' => $expectedArrival,
            'dispatch_date' => $shipment->dispatch_date?->toDateString(),
            'actual_delivery_date' => $shipment->actual_delivery_date?->toDateString(),
            'carrier' => $shipment->carrier_name,
            'carrier_name' => $shipment->carrier_name,
            'tracking_number' => $shipment->tracking_number,
            'waybill_number' => $shipment->waybill_number,
            'vehicle_plate_number' => $shipment->vehicle_plate_number,
            'driver_name' => $shipment->driver_name,
            'driver_contact' => $shipment->driver_contact,
            'sscc' => $shipment->sscc,
            'is_cold_chain' => (bool) $shipment->is_cold_chain,
            'pickup' => [
                'location' => $pickupLocation,
                'address' => $pickupAddress,
                'contact' => $contactName ? [
                    'name' => $contactName,
                    'phone' => $contactPhone,
                ] : null,
            ],
            'supplier' => [
                'name' => $shipment->supplier?->name,
                'address' => $pickupAddress,
                'pickup_address' => $pickupAddress,
                'pickup_location' => $pickupLocation,
                'contact_name' => $contactName,
                'contact_phone' => $contactPhone,
            ],
            'destination' => [
                'facility' => $shipment->destination_facility,
                'location' => $shipment->destination_facility,
                'address' => $shipment->destination_facility,
            ],
            'items' => $shipment->lines->map(fn ($line): array => [
                'sku' => $line->purchaseOrderLine?->item?->sku,
                'name' => $line->purchaseOrderLine?->item?->name,
                'quantity' => $line->quantity,
                'unit' => $line->purchaseOrderLine?->item?->unit,
                'po_line_id' => $line->po_line_id,
                'pickup_location' => $pickupAddress ?: $pickupLocation,
                'lot_number' => $line->lot_number,
                'serial_number' => $line->serial_number,
                'expiry_date' => $line->expiry_date?->toDateString(),
            ])->values()->all(),
            'status_callback' => [
                'method' => 'PATCH',
                'path' => '/api/v1/integrations/fleet/supplier-pickups/'.$shipment->shipment_number.'/status',
            ],
        ];
    }
}