# Administration (SAS) User Sync API — LOG 1 (HIMS)

## Overview

Option 1 (Administration-initiated sync): the Administration / Security & Administration System (SAS) calls LOG 1 (HIMS) over HTTPS to:
1. **Pull existing internal staff accounts** (`GET /users`) so SAS can merge them without deleting HIMS `users.id` rows (preserving all inventory, procurement, receiving, and audit ownership).
2. **Provision new LOG 1 staff accounts** or **link existing accounts** (`POST /users`) using `sas_user_id`.
3. **Update profile/role/department or deactivate/reactivate accounts** (`PATCH /users/{identifier}`).

External Supplier Portal accounts (`VendorAdministrator`, `VendorOperations`, `VendorFinance`) and `SuperAdministrator` / protected accounts are excluded from external mutation. Accounts are deactivated rather than hard-deleted.

## Authentication & Rate Limiting

- **Base URL:** `https://supply.djnrmhs.com/api/v1/integrations/admin`
- **Headers:**
  - `X-API-Key: <HIMS_ADMIN_API_KEY>` (SHA-256 hex digest stored in `ADMIN_INTEGRATION_API_KEY_SHA256`, separate from Fleet and Finance keys)
  - `Accept: application/json`
  - `Content-Type: application/json` (for `POST` / `PATCH`)
- **Rate limit:** `60` requests/minute (`throttle:60,1`).
- **Auth errors:** `401 Unauthorized` (missing/invalid key), `503 Service Unavailable` (key hash not configured).

## Endpoints

### 1. List Internal Staff Accounts
`GET /api/v1/integrations/admin/users`

Optional query params: `per_page` (`1–100`, default `25`), `page`, `updated_since` (ISO-8601/date), `status`, `role`, `department`.

### 2. Lookup Single Internal Staff Account
`GET /api/v1/integrations/admin/users/{identifier}`

`{identifier}` matches `sas_user_id`, `employee_id`, `email`, or numeric `hims_user_id`.

### 3. Create or Link Staff Account
`POST /api/v1/integrations/admin/users`

- **If `sas_user_id` or `email` matches an existing mutable internal staff user:** links `sas_user_id` without changing `hims_user_id`, applies any profile/role/department updates, and returns `200 OK` (`"action": "linked" | "updated" | "unchanged"`).
- **If no existing user matches:** creates a new account in `pending_activation` status with an auto-generated `EMP-XXXX` identifier (unless a unique `employee_id` is supplied), notifies active HIMS administrators who can manage users, sends the standard HIMS account-activation email (when `send_activation_email` is `true`, the default), and returns `201 Created` (`"action": "created"`). The in-app notification opens the provisioned user's HIMS record and is deduplicated per recipient.

Allowed `role` values:
`administrator`, `inventory_manager`, `warehouse_staff`, `pharmacy_staff`, `finance_reviewer`, `auditor`, `viewer`

Sample `POST` body:
```json
{
  "sas_user_id": "SAS-USR-00142",
  "email": "maria.santos@djnrmhs.gov.ph",
  "first_name": "Maria",
  "middle_name": "Clara",
  "surname": "Santos",
  "department": "Supply Chain",
  "role": "warehouse_staff",
  "send_activation_email": true
}
```

### 4. Update Role, Profile, Link, or Status (Deactivate/Reactivate)
`PATCH /api/v1/integrations/admin/users/{identifier}`

Supports optional fields: `sas_user_id`, `email`, `first_name`, `middle_name`, `surname`, `name`, `department`, `role`, `status` (`active` or `inactive`).

- **Idempotent:** Re-sending the current state returns `200 OK` with `"unchanged": true` and no duplicate audit log.
- **Session revocation:** Setting `status: "inactive"` or changing `email` automatically revokes all active HIMS sessions, API tokens, and trusted devices.
- **Safety guards:**
  - Protected / `SuperAdministrator` accounts return `403 Forbidden`.
  - Demoting or deactivating the last active administrator returns `422 Unprocessable Entity`.
  - Activating a `pending_activation` user before password setup returns `422 Unprocessable Entity`.

### 5. Pull Staff Account Requests Queue (LOG 1 → Admin Sync)
`GET /api/v1/integrations/admin/account-requests`

Optional query params:
- `status`: `pending` (default), `provisioned`, `rejected`, `cancelled`, or `all`
- `per_page`: `1–100` (default `25`)
- `updated_since`: ISO-8601 date/timestamp

`GET /api/v1/integrations/admin/account-requests/{identifier}`
- `{identifier}` matches `request_number` (e.g., `AR-20261204-0001`) or numeric `id`.

**How Admin approves & fulfills a request:**
Call the existing `POST /api/v1/integrations/admin/users` with the approved user payload (and optional `"request_id": "AR-20261204-0001"` and `"reviewed_by_name": "Jeric"`). HIMS automatically creates/links the user, sends the activation email, marks the matching pending request as `provisioned` (matching by `request_id` or `email`), and returns `"fulfilled_request_number"` in the response.

### 6. Reject a Pending Account Request
`PATCH /api/v1/integrations/admin/account-requests/{identifier}/reject`

Body:
```json
{
  "rejection_reason": "Employee not yet cleared in HR 1.",
  "reviewed_by_name": "Jeric"
}
```
- Idempotent if already rejected with the same reason.
- Returns `422 Unprocessable Entity` if the request is already `provisioned` or `cancelled`.
