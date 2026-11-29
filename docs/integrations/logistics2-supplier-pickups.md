# Logistics 2 Supplier Pickup API

## Endpoints

Base URL (Production): `https://supply.djnrmhs.com/api/v1/integrations`

- **List active supplier pickups:** `GET /api/v1/integrations/fleet/supplier-pickups`
- **Lookup single supplier pickup:** `GET /api/v1/integrations/fleet/supplier-pickups/{shipment_number}`
- **Report transport/dock milestone:** `PATCH /api/v1/integrations/fleet/supplier-pickups/{shipment_number}/status`

The collection returns purchase-order Advance Ship Notices (ASNs) awaiting pickup or currently in transit (`created`, `picked_up`, `in_transit`, `out_for_delivery`). Shipments leave the active polling list once `arrived_at_dock` is reported, while remaining retrievable through the single-record lookup endpoint. HIMS Goods Receipt (GRN) remains locked until the shipment reaches `arrived_at_dock`.

## Authentication & Rate Limiting

All `/api/v1/integrations/fleet/*` endpoints share the same `EnsureFleetApiKey` middleware (`FLEET_INTEGRATION_API_KEY_SHA256`).

- **Authorized credential:** Logistics 2's existing `X-API-Key` for `/fleet/deliveries` is already authorized for `/fleet/supplier-pickups` in the same environment—no separate API key or Sanctum user token is required.
- **Transport:** Always send `X-API-Key` over HTTPS. Never pass the key in query parameters, source control, logs, or chat.
- **Rate limit:** `60` requests per minute (`throttle:60,1`, shared per client IP across Fleet integration routes; returns `429 Too Many Requests` with `Retry-After` when exceeded). Polling both `/deliveries` and `/supplier-pickups` every 2 minutes uses ~1–3 requests/minute even with multi-page results, leaving ample headroom for `PATCH` callbacks. Staggering the two pollers by ~30–60 seconds is recommended to avoid burst spikes.
- **Auth responses:** `401 Unauthorized` when missing/invalid; `503 Service Unavailable` if the key hash is not configured in HIMS.

## Polling & Pagination

- **Recommended polling interval:** Every **2 minutes**.
- **Query parameters:** Optional `per_page` (`1`–`100`, default `25`) and `page` (`1..last_page`).

```http
GET /api/v1/integrations/fleet/supplier-pickups?per_page=25
X-API-Key: <shared-secret>
Accept: application/json
```

The list endpoint uses standard Laravel pagination (`current_page`, `data`, `first_page_url`, `last_page`, `next_page_url`, `per_page`, `total`). Poll from `page=1` through `last_page` on each cycle.

## Pickup Payload Schema

New supplier ASNs start in HIMS with `shipment_status: "created"` and expose `status: "ready_for_pickup"` for Fleet scheduling. Both top-level convenience fields (`delivery_id`, `asn_number`, `purchase_order_number`, `expected_arrival_date`, `carrier`) and structured details (`supplier` pickup address/contact, `destination`, `is_cold_chain`, item lot/expiry metadata, and `status_callback`) are returned:

```json
{
  "delivery_id": "ASN-20261127-TTV94CDF",
  "delivery_type": "supplier_pickup",
  "asn_number": "ASN-20261127-TTV94CDF",
  "shipment_number": "ASN-20261127-TTV94CDF",
  "purchase_order_number": "PO-20261127-170728-XAZU",
  "purchase_order": {
    "number": "PO-20261127-170728-XAZU"
  },
  "status": "ready_for_pickup",
  "shipment_status": "created",
  "expected_arrival_date": "2026-12-31",
  "expected_arrival": "2026-12-31",
  "dispatch_date": null,
  "actual_delivery_date": null,
  "carrier": "HIMS LOGISTICS",
  "carrier_name": "HIMS LOGISTICS",
  "tracking_number": null,
  "waybill_number": null,
  "vehicle_plate_number": null,
  "driver_name": null,
  "driver_contact": null,
  "sscc": null,
  "is_cold_chain": false,
  "supplier": {
    "name": "Synthetic Supplier Inc.",
    "pickup_address": "10 Supplier Avenue, City",
    "pickup_location": "Synthetic Supplier Inc. - Registered Address",
    "contact_name": "Synthetic Supplier Contact",
    "contact_phone": "09000000000"
  },
  "destination": {
    "facility": "Central Hospital Receiving Dock"
  },
  "items": [
    {
      "sku": "FCAST-ALCOHOL-500",
      "name": "Isopropyl Alcohol 70% 500 mL",
      "quantity": 18,
      "unit": "Bottle",
      "po_line_id": 1,
      "lot_number": null,
      "serial_number": null,
      "expiry_date": null
    }
  ],
  "status_callback": {
    "method": "PATCH",
    "path": "/api/v1/integrations/fleet/supplier-pickups/ASN-20261127-TTV94CDF/status"
  }
}
```

Single-record lookup (`GET /api/v1/integrations/fleet/supplier-pickups/{shipment_number}`) wraps the object in `{ "data": { ... } }`.

## Reporting Pickup & Delivery Milestones (`PATCH .../status`)

`PATCH /api/v1/integrations/fleet/supplier-pickups/{shipment_number}/status`

### Operational Trigger Rules

- **`picked_up`:** Send **only when the driver has physically picked up and confirmed custody** of the supplies from the supplier (do not send on dispatch assignment or while en route to the supplier). HIMS records a formal supplier-to-carrier Chain of Custody transfer (`event_type: "supplier_pickup"`) and sets `dispatch_date`.
- **`in_transit` / `out_for_delivery`:** Optional intermediate transport updates while the shipment is moving toward the hospital.
- **`arrived_at_dock`:** Send upon **actual physical arrival and unloading handoff at the hospital receiving dock** (after checking outer `package_condition` and optional cold-chain readings)—**do not wait** for HIMS receiving (GRN) or QC/IAR inspection. HIMS intentionally locks Goods Receipt and inspection until Logistics 2 reports `arrived_at_dock`.

### Allowed Transitions

1. A new ASN (`ready_for_pickup` / `created`) **must** first transition to `picked_up`. Attempting to jump directly from `created` to `in_transit`, `out_for_delivery`, or `arrived_at_dock` returns `422 Unprocessable Entity`.
2. After `picked_up`, Logistics 2 may either:
   - report intermediate transit milestones in forward order (`picked_up` → `in_transit` → `out_for_delivery` → `arrived_at_dock`), **or**
   - report `picked_up` at supplier pickup and then directly `arrived_at_dock` upon arrival at the hospital receiving dock (`picked_up` → `arrived_at_dock`).
3. **Duplicate & retry handling:**
   - **Same current status repeated (`idempotent`):** If HIMS already has the shipment in the exact status being sent (e.g., `picked_up` sent twice while still `picked_up`, or `arrived_at_dock` retried after a network timeout), HIMS returns `200 OK` with `"unchanged": true` and does **not** create duplicate Chain-of-Custody or Audit entries, nor overwrite fields.
   - **Out-of-order / stale earlier status:** If the shipment has already advanced to a later milestone (e.g., already `arrived_at_dock`, and an older queued job re-sends `picked_up`), HIMS rejects the backward transition with `422 Unprocessable Entity` on `errors.status`.

### Callback Request Fields

| Field | Type | Requirement | Notes |
| --- | --- | --- | --- |
| `status` | string | **Required** | `picked_up`, `in_transit`, `out_for_delivery`, or `arrived_at_dock` |
| `dispatch_date` | `YYYY-MM-DD` | Optional | Defaults to today on `picked_up`; cannot be in the future |
| `carrier_name` (or `carrier`) | string (max 150) | Optional | Carrier / fleet name |
| `tracking_number` | string (max 100) | Optional | Fleet tracking / dispatch reference |
| `waybill_number` | string (max 100) | Optional | Supplier DR / waybill number |
| `vehicle_plate_number` | string (max 50) | Optional | Assigned vehicle plate |
| `driver_name` | string (max 150) | Optional | Assigned driver full name |
| `driver_contact` | string (max 50) | Optional | Assigned driver contact number |
| `actual_delivery_date` | `YYYY-MM-DD` | **Required when `status = arrived_at_dock`** | Must be `<= today` and `>= dispatch_date` |
| `package_condition` | string | **Required when `status = arrived_at_dock`** | `good_order`, `damaged_packaging`, `tampered_seal`, or `seal_intact` |
| `temp_min` | numeric (`-50` to `100`) | Optional | Cold-chain minimum °C reading (`< 2°C` flags excursion when `is_cold_chain` is true) |
| `temp_max` | numeric (`-50` to `100`) | Optional | Cold-chain maximum °C reading (`> 8°C` flags excursion when `is_cold_chain` is true; must be `>= temp_min`) |
| `temp_logger_serial` | string (max 80) | Optional | Data logger serial number |
| `notes` | string (max 1000) | Optional | Appended to shipment notes with `Logistics2:` prefix |

### Example Callbacks

**1. Supplier Pickup (`picked_up`):**
```json
{
  "status": "picked_up",
  "dispatch_date": "2026-11-29",
  "carrier_name": "Logistics2 Fleet",
  "tracking_number": "FLT-2026-00042",
  "vehicle_plate_number": "SAA-1234",
  "driver_name": "Juan Dela Cruz",
  "driver_contact": "09171234567"
}
```

**2. Hospital Dock Arrival (`arrived_at_dock`):**
```json
{
  "status": "arrived_at_dock",
  "actual_delivery_date": "2026-11-29",
  "package_condition": "good_order",
  "waybill_number": "WB-99201",
  "notes": "Delivered to Central Hospital Receiving Dock."
}
```

Each state change is atomically recorded in HIMS `shipments`, the append-only `chain_of_custody_logs` ledger (`verification_method: "fleet_integration"`), and `audit_logs` (`source: "fleet_integration"`).

### `PATCH` Success & Duplicate Responses (`200 OK`)

**1. First-time milestone transition (`200 OK`, `"unchanged": false`):**
```json
{
  "data": {
    "delivery_id": "ASN-20261127-TTV94CDF",
    "delivery_type": "supplier_pickup",
    "asn_number": "ASN-20261127-TTV94CDF",
    "shipment_number": "ASN-20261127-TTV94CDF",
    "purchase_order_number": "PO-20261127-170728-XAZU",
    "purchase_order": { "number": "PO-20261127-170728-XAZU" },
    "status": "picked_up",
    "shipment_status": "picked_up",
    "expected_arrival_date": "2026-12-31",
    "expected_arrival": "2026-12-31",
    "dispatch_date": "2026-11-29",
    "actual_delivery_date": null,
    "carrier": "Logistics2 Fleet",
    "carrier_name": "Logistics2 Fleet",
    "tracking_number": "FLT-2026-00042",
    "waybill_number": null,
    "vehicle_plate_number": "SAA-1234",
    "driver_name": "Juan Dela Cruz",
    "driver_contact": "09171234567",
    "sscc": null,
    "is_cold_chain": false,
    "supplier": {
      "name": "Synthetic Supplier Inc.",
      "pickup_address": "10 Supplier Avenue, City",
      "pickup_location": "Synthetic Supplier Inc. - Registered Address",
      "contact_name": "Synthetic Supplier Contact",
      "contact_phone": "09000000000"
    },
    "destination": { "facility": "Central Hospital Receiving Dock" },
    "items": [
      {
        "sku": "FCAST-ALCOHOL-500",
        "name": "Isopropyl Alcohol 70% 500 mL",
        "quantity": 18,
        "unit": "Bottle",
        "po_line_id": 1,
        "lot_number": null,
        "serial_number": null,
        "expiry_date": null
      }
    ],
    "status_callback": {
      "method": "PATCH",
      "path": "/api/v1/integrations/fleet/supplier-pickups/ASN-20261127-TTV94CDF/status"
    }
  },
  "unchanged": false
}
```

**2. Duplicate / Retry of Current Status (`200 OK`, `"unchanged": true`):**
```json
{
  "data": {
    "delivery_id": "ASN-20261127-TTV94CDF",
    "status": "picked_up",
    "shipment_status": "picked_up",
    "...": "..."
  },
  "unchanged": true
}
```

## Error Responses

Always send `Accept: application/json` so validation and routing errors return JSON.

- **`401 Unauthorized`** — Missing or invalid `X-API-Key`:
  ```json
  { "message": "Unauthenticated." }
  ```
- **`404 Not Found`** — Unknown `shipment_number` or non-PO shipment on `GET` lookup / `PATCH`:
  ```json
  { "message": "Not Found" }
  ```
- **`422 Unprocessable Entity`** — Validation failure, skipped `picked_up`, backward/stale status transition, missing `actual_delivery_date` or `package_condition` on `arrived_at_dock`, or invalid date/temperature range:
  ```json
  {
    "message": "Shipment cannot move from arrived_at_dock to picked_up; report picked_up first and advance Logistics2 milestones in forward order.",
    "errors": {
      "status": [
        "Shipment cannot move from arrived_at_dock to picked_up; report picked_up first and advance Logistics2 milestones in forward order."
      ]
    }
  }
  ```
  Example missing dock-arrival fields:
  ```json
  {
    "message": "The actual delivery date field is required when status is arrived at dock. (and 1 more error)",
    "errors": {
      "actual_delivery_date": ["The actual delivery date field is required when status is arrived at dock."],
      "package_condition": ["The package condition field is required when status is arrived at dock."]
    }
  }
  ```
- **`429 Too Many Requests`** — Exceeded 60 requests/minute; inspect `Retry-After` header before retrying:
  ```json
  { "message": "Too Many Attempts." }
  ```
- **`503 Service Unavailable`** — `FLEET_INTEGRATION_API_KEY_SHA256` is not configured in HIMS:
  ```json
  { "message": "Fleet integration is not configured." }
  ```
