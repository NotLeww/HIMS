<?php

namespace App\Services\Logistics;

use App\Models\MaterialRequisition;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class FleetTransportStatusService
{
    public const CACHE_TTL_SECONDS = 600;

    public static function cacheKey(string $requisitionNumber): string
    {
        return 'fleet_transport_status:'.$requisitionNumber;
    }

    /** @return array<string, mixed>|null */
    public function cached(MaterialRequisition $requisition): ?array
    {
        $cached = Cache::get(self::cacheKey((string) $requisition->requisition_number));

        return is_array($cached) ? $cached : null;
    }
    /**
     * Query Logistics 2 for the live transport status of a Fleet-designated requisition.
     * Read-only: never mutates HIMS requisition status or department acknowledgment.
     *
     * @return array{
     *     available: bool,
     *     state: string,
     *     message: ?string,
     *     data: ?array<string, mixed>,
     *     checked_at: string
     * }
     */
    public function fetch(MaterialRequisition $requisition): array
    {
        $checkedAt = now()->toISOString();

        if ($requisition->delivery_method !== 'fleet'
            || ! in_array($requisition->status, ['issued', 'acknowledged'], true)) {
            return [
                'available' => false,
                'state' => 'not_eligible',
                'message' => 'Fleet transport status is only available for issued Hospital Fleet requisitions.',
                'data' => null,
                'checked_at' => $checkedAt,
            ];
        }

        $baseUrl = rtrim((string) config('services.fleet.transport_status_base_url', ''), '/');
        $apiKey = (string) config('services.fleet.transport_status_api_key', '');
        $timeout = max(2, min(30, (int) config('services.fleet.transport_status_timeout', 8)));

        if ($baseUrl === '' || $apiKey === '') {
            return [
                'available' => false,
                'state' => 'unconfigured',
                'message' => 'Logistics 2 transport status lookup is not configured yet.',
                'data' => null,
                'checked_at' => $checkedAt,
            ];
        }

        $deliveryId = rawurlencode((string) $requisition->requisition_number);
        $url = "{$baseUrl}/api/v1/integrations/deliveries/{$deliveryId}/transport-status";

        try {
            $response = Http::acceptJson()
                ->withHeader('X-API-Key', $apiKey)
                ->timeout($timeout)
                ->get($url);
        } catch (ConnectionException) {
            return [
                'available' => false,
                'state' => 'unavailable',
                'message' => 'Unable to reach Logistics 2 Fleet service right now. Try refreshing shortly.',
                'data' => null,
                'checked_at' => $checkedAt,
            ];
        } catch (Throwable) {
            return [
                'available' => false,
                'state' => 'unavailable',
                'message' => 'Transport status lookup failed unexpectedly.',
                'data' => null,
                'checked_at' => $checkedAt,
            ];
        }

        if ($response->status() === 404) {
            return [
                'available' => false,
                'state' => 'not_found',
                'message' => 'No Fleet reservation or dispatch recorded yet in Logistics 2 for this delivery.',
                'data' => null,
                'checked_at' => $checkedAt,
            ];
        }

        if (in_array($response->status(), [401, 403], true)) {
            return [
                'available' => false,
                'state' => 'unauthorized',
                'message' => 'Logistics 2 rejected the configured transport status API key or scope.',
                'data' => null,
                'checked_at' => $checkedAt,
            ];
        }

        if ($response->status() === 429) {
            return [
                'available' => false,
                'state' => 'rate_limited',
                'message' => 'Logistics 2 rate limit reached. Please try again in a moment.',
                'data' => null,
                'checked_at' => $checkedAt,
            ];
        }

        if (! $response->successful()) {
            return [
                'available' => false,
                'state' => 'unavailable',
                'message' => "Logistics 2 returned HTTP {$response->status()}.",
                'data' => null,
                'checked_at' => $checkedAt,
            ];
        }

        $json = $response->json();
        $payload = is_array($json) && isset($json['data']) && is_array($json['data'])
            ? $json['data']
            : (is_array($json) ? $json : []);

        $timestamps = is_array($payload['timestamps'] ?? null)
            ? $payload['timestamps']
            : (is_array($payload['actual_trip_timestamps'] ?? null) ? $payload['actual_trip_timestamps'] : []);

        $result = [
            'available' => true,
            'state' => 'ok',
            'message' => null,
            'data' => [
                'delivery_id' => $payload['delivery_id'] ?? $requisition->requisition_number,
                'reservation_number' => $payload['reservation_number'] ?? Arr::get($payload, 'reservation.number'),
                'reservation_status' => $payload['reservation_status'] ?? Arr::get($payload, 'reservation.status'),
                'dispatch_number' => $payload['dispatch_number'] ?? Arr::get($payload, 'dispatch.number'),
                'dispatch_status' => $payload['dispatch_status'] ?? Arr::get($payload, 'dispatch.status'),
                'trip_status' => $payload['trip_status'] ?? Arr::get($payload, 'trip.status'),
                'transport_status' => $payload['transport_status'] ?? $payload['status'] ?? null,
                'delivery_proof_status' => $payload['delivery_proof_status'] ?? Arr::get($payload, 'delivery_proof.status'),
                'timestamps' => array_filter([
                    'requested_pickup_at' => $timestamps['requested_pickup_at'] ?? $payload['requested_pickup_at'] ?? null,
                    'reserved_at' => $timestamps['reserved_at'] ?? $payload['reserved_at'] ?? null,
                    'dispatched_at' => $timestamps['dispatched_at'] ?? $payload['dispatched_at'] ?? null,
                    'started_at' => $timestamps['started_at'] ?? $payload['started_at'] ?? null,
                    'picked_up_at' => $timestamps['picked_up_at'] ?? $payload['picked_up_at'] ?? null,
                    'en_route_at' => $timestamps['en_route_at'] ?? $payload['en_route_at'] ?? null,
                    'departed_at' => $timestamps['departed_at'] ?? $payload['departed_at'] ?? null,
                    'arrived_at' => $timestamps['arrived_at'] ?? $payload['arrived_at'] ?? null,
                    'completed_at' => $timestamps['completed_at'] ?? $payload['completed_at'] ?? null,
                    'delivered_at' => $timestamps['delivered_at'] ?? $payload['delivered_at'] ?? null,
                    'proof_recorded_at' => $timestamps['proof_recorded_at'] ?? $payload['proof_recorded_at'] ?? null,
                    'updated_at' => $timestamps['updated_at'] ?? $payload['updated_at'] ?? $payload['as_of'] ?? null,
                ], fn ($value) => filled($value)),
            ],
            'checked_at' => $checkedAt,
        ];

        Cache::put(self::cacheKey((string) $requisition->requisition_number), $result, self::CACHE_TTL_SECONDS);

        return $result;
    }
}
