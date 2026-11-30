# Supply Chain Integration Map

## Purpose and status

This is a first-pass map based on the systems list shared by Supply Chain and the HIMS repository. The list identifies possible systems, but does not establish that each system is already deployed, has an API, or is owned by the department shown. Confirm system owners, environments, identifiers, and contracts before connecting systems.

## Current HIMS capabilities observed in the repository

- HIMS has APIs for inventory items, storage locations, suppliers, purchase orders, procurement requests, material requisitions, goods receipts, warehouse tasks, and related inventory/procurement workflows.
- The API routes for these workflows generally use Sanctum authentication, permissions, and additional API middleware. They are not automatically ready for external machine-to-machine access. With device security enabled, personal bearer-token use is restricted.
- Dedicated Fleet integration feeds exist at `GET /api/v1/integrations/fleet/deliveries` for eligible issued material requisitions and `GET /api/v1/integrations/fleet/supplier-pickups` for supplier PO/ASN shipments. Both use `X-API-Key`; Logistics2 can report PO shipment milestones through the supplier-pickup status callback.
- HIMS includes supplier, purchase order, cost-center budget/encumbrance, supplier invoice, goods receipt, logistics document, and inbound supplier shipment records.
- The repository does not show a dedicated external General Ledger, Accounts Payable, disbursement, or clinical-system integration endpoint. Finance capabilities shown in the shared systems list may belong to a separate system.

## Proposed integration map

| Priority | System handoff | Recommended direction and data | Source of truth / boundary | Readiness |
| --- | --- | --- | --- | --- |
| 1 | Supply Chain → Fleet & Transportation Management | HIMS exposes eligible material requisitions through `/deliveries` and supplier PO/ASN pickups through `/supplier-pickups`. Logistics2 can return pickup, transit, out-for-delivery, and dock-arrival milestones for PO-linked shipments. | HIMS owns requisitions, purchase orders, and receiving; Logistics2 owns trip, vehicle, driver, route, and transport events. Do not let Logistics2 change stock or acknowledge department requisitions on behalf of the receiver. | Both list/detail feeds and the supplier-pickup status callback are implemented in the repository. Confirm the staging URL, deployed contract, and credentials with LOG2 before enabling production polling. |
| 2 | Department systems → Supply Chain | Department systems may submit or track supply requisitions using department code, item identifier, requested quantity, required date, urgency, and a source-system reference. HIMS returns requisition/approval/fulfillment state. | Department system owns its clinical workflow; HIMS owns stock availability, reservation, issue, and inventory ledger. Avoid sending patient names, identifiers, diagnoses, or other patient-level data for routine supply requests. | HIMS material-requisition workflow and API exist, but current routes use HIMS authentication/permissions and return broader records. Define a separate narrow integration contract before external use. |
| 3 | Supply Chain ↔ Finance Management Transaction Core | HIMS can send approved purchase request/PO commitments and accepted receipt/invoice-match evidence. Finance can return budget availability, GL/fund/cost-center references, AP status, and payment/disbursement status if agreed. | Recommended: Finance owns budget authorization, GL coding, AP, and payment; HIMS owns requisition, sourcing/PO, receiving/acceptance, and stock. Use stable PO/GRN/invoice references and reconcile totals/currency. | Phase 1 read-only Finance API (`/api/v1/integrations/finance/{commitments,receipts,invoices,budgets}`) is implemented behind a dedicated `X-API-Key` (`FINANCE_INTEGRATION_API_KEY_SHA256`, fails closed until configured). New POs also include an internal Finance Reviewer step before Supply Chain DOA approval. Phase 2 inbound AP/payment callbacks await Finance team contract sign-off. See [Finance Integration Readiness](finance-integration-readiness.md). |
| 4 | Supplier/Vendor Management ↔ Supply Chain | If a separate vendor master exists, agree whether it or HIMS owns supplier identity. Sync a stable vendor ID, legal/display name, active status, and approved purchasing/contact fields. | Choose one supplier master. Keep a cross-reference ID; do not match vendors by name alone. Limit banking, tax, and contact data to the systems and users that need it. | HIMS has supplier management, supplier portal, and supplier APIs. A separate external vendor-master connection is not established by repository evidence. |
| 5 | Smart Warehousing System / Inventory Management System ↔ HIMS | If SWS is separate, exchange warehouse tasks, pick/pack/stage/dispatch events, item/batch/location references, and confirmed movement quantities. If it is a HIMS module, keep it on existing HIMS services and APIs rather than syncing duplicate stock ledgers. | HIMS inventory movement ledger remains authoritative unless the organization explicitly designates another inventory system. Every physical stock change must reconcile to the HIMS movement/quantity controls. | HIMS contains warehouse-task, stock-movement, and inventory workflows. Confirm whether SWS is a separate product or the HIMS Smart Warehousing module. |
| 6 | Document Tracking & Logistics Records System (DTRS) ↔ Supply Chain / Finance | Exchange PO, GRN, delivery receipt, waybill, inspection/acceptance, and document references/statuses. Prefer document IDs, checksums, and controlled links over copying files between systems. | HIMS already tracks logistics documents and supplier inbound shipments. DTRS should retain document provenance and access control; Finance consumes accepted evidence for matching. | HIMS DTRS and inbound Shipment workflow exist. Do not use inbound supplier Shipment records as the outbound department-delivery source. |
| 7 | Clinical, diagnostic, pharmacy, OR, diet, and patient-access systems → Supply Chain | Start with aggregate consumption or forecast signals by item, department, and time period. Consider request creation only where the department has no suitable HIMS requisition workflow. | Clinical systems own patient care records; HIMS owns inventory and fulfillment. Keep patient-identifiable data outside Supply Chain integrations unless a documented, necessary workflow requires it. | HIMS has requisition and demand-planning workflows. No direct connector to the listed clinical or patient-access systems was found in the API routes inspected. Lower priority until owners and data requirements are known. |

## Suggested rollout

1. **Fleet pilot:** configure a staging key and URL, test `/deliveries` against synthetic requisitions and `/supplier-pickups` against a synthetic PO ASN, and verify the agreed supplier-shipment status callbacks.
2. **Department requisition pilot:** select one department system, agree item/department identifiers and approval behavior, and expose only the minimum requisition fields through a partner-specific API.
3. **Finance handoff:** map PO, cost center/fund, accepted GRN quantities, supplier invoice match, and payment status with Finance before automating any budget or accounting writes.
4. **Supplier/vendor and DTRS links:** confirm which application owns supplier IDs and documents, then define cross-reference and evidence rules.
5. **Clinical demand feeds:** begin with aggregate data for forecasting. Add patient-level data only after a specific workflow and approved data boundary are documented.

## Integration standards for each partner

- Give each partner its own credential and least-privilege endpoints. Do not reuse the Fleet API key for another department.
- Use HTTPS, keep secrets in deployment secret storage, rotate them through a coordinated process, and never include keys in URLs, logs, screenshots, or source control.
- Document direction, source of truth, field definitions, status transitions, retry behavior, rate limits, idempotency, pagination/cursor strategy, and reconciliation owner.
- Use stable external identifiers and idempotency keys for writes. Separate read access from write access.
- Log integration events and outcomes without logging credentials or unnecessary personal/clinical data.
- Keep external access separate from browser/session APIs and HIMS user permissions unless the partner has a real HIMS user workflow.

## Items to confirm from the systems list

- Which listed products are separate applications versus HIMS modules?
- For each connection, which team owns the endpoint, hosting, API documentation, staging environment, and support contact?
- Which system is authoritative for department codes, item SKUs, vendor IDs, cost centers, and status values?
- Does Fleet only need to read eligible deliveries, or must it send scheduling and delivery events back?
- Which department should be the first requisition pilot after Fleet?
