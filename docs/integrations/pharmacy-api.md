# Pharmacy Management System (PMS) Integration API — LOG 1 (HIMS)

## Overview

Phase 1 Pharmacy integration lets the Pharmacy Management System (PMS) query Central Supply stock/FEFO batch availability and submit/track department replenishment requisitions in LOG 1 (HIMS). All exchanges are department-level supply records—no patient names, MRNs, prescriptions, or clinical PHI are accepted or returned.

## Authentication & Rate Limiting

- **Base URL:** `https://supply.djnrmhs.com/api/v1/integrations/pharmacy`
- **Headers:**
  - `X-API-Key: <HIMS_PHARMACY_API_KEY>` (SHA-256 hex digest stored in `PHARMACY_INTEGRATION_API_KEY_SHA256`, separate from Fleet, Finance, and Admin keys)
  - `Accept: application/json`
  - `Content-Type: application/json` (for `POST`)
- **Rate limit:** `60` requests/minute (`throttle:60,1`).
- **Auth errors:** `401 Unauthorized` (missing/invalid key), `503 Service Unavailable` (key hash not configured).

## Endpoints

### 1. Browse Central Supply Catalog & FEFO Availability
`GET /api/v1/integrations/pharmacy/catalog`

Optional query params: `per_page` (`1–100`, default `25`), `page`, `search`, `sku`, `barcode`, `regulatory_category`, `in_stock_only` (`1`/`true`), `updated_since`.

### 2. Lookup Single Medicine / Supply Item
`GET /api/v1/integrations/pharmacy/catalog/{identifier}`

`{identifier}` matches `sku`, `barcode_value`, `pndf_code`, or numeric `item_id`. Returns active item metadata (`generic_name`, `brand_name`, `dosage_form_strength`, `pndf_code`, `regulatory_category`, `lasa_group_code`, `temperature_classification`), `available_quantity`, `nearest_expiry_date`, and active non-expired `batches[]` ordered by FEFO.

### 3. List Pharmacy Requisitions
`GET /api/v1/integrations/pharmacy/requisitions`

Returns only Pharmacy (`CC-PHARM`) requisitions. Optional query params: `per_page`, `page`, `status`, `updated_since`.

### 4. Lookup Single Pharmacy Requisition
`GET /api/v1/integrations/pharmacy/requisitions/{requisitionNumber}`

Returns current status (`pending_approval`, `approved`, `picking`, `issued`, `acknowledged`, `rejected`, `cancelled`), timestamps, and line-level issued quantities + batch/expiry details.

### 5. Submit Pharmacy Replenishment Requisition
`POST /api/v1/integrations/pharmacy/requisitions`

Sample `POST` body:
```json
{
  "external_reference": "PMS-REQ-2026-0042",
  "urgency": "urgent",
  "required_date": "2026-12-06",
  "delivery_method": "fleet",
  "destination_location": "Main Building, Ground Floor, Central Pharmacy",
  "delivery_contact_name": "Chief Pharmacist",
  "delivery_contact_phone": "09171234567",
  "justification": "Weekly ward stock replenishment",
  "items": [
    {
      "sku": "MED-AMOX-500",
      "quantity": 50
    }
  ]
}
```

- Always scoped to `department: "Pharmacy"` (`CC-PHARM`) and defaults line allocation strategy to `FEFO`.
- Also accepts PMS field aliases: `pms_request_id`, `requesting_department`, `request_date`, `priority` (`Normal`/`Low`/`Routine` -> `routine`, `High`/`Urgent` -> `urgent`, `Emergency`/`STAT`/`Critical` -> `stat_emergency`), `purpose`, `remarks`, and per-line `medicine_code` (alias for `sku`), `quantity_requested` (alias for `quantity`), `product_name`, `form_strength`, `stock_at_request`, `quantity_fulfilled`, `unit`, and `specifications` (plus flat single-item payloads without an `items[]` wrapper).
- Catalog lookup matches `item_id` or `sku`/`medicine_code`/`barcode_value`/`pndf_code` first (case-insensitive), then falls back to unique active catalog matching by `product_name` + `form_strength` (normalizing spacing/word order such as `Tablet 500 mg` -> `500mg Tablet`); ambiguous or missing items return `422`.
- Returns `201 Created` with the created `requisition_number` (`MR-YYYYMMDD-XXXX`).
