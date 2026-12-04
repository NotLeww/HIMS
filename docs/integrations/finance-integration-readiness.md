# Finance Integration Readiness (LOG 1)

## Status

**Phase 1 (Read-Only Outbound API) and Phase 2 (Inbound Voucher/DV & Payment Status Callbacks) are implemented** in HIMS behind a dedicated `X-API-Key` (`FINANCE_INTEGRATION_API_KEY_SHA256`, `EnsureFinanceApiKey` middleware) and fail closed with `503` until configured. Finance callbacks record AP/voucher/payment references in dedicated `finance_*` fields and `audit_logs` without altering HIMS procurement, receiving, or stock balances.

## HIMS capabilities confirmed in the repository

- Procurement workflows include purchase requests, sourcing/quotes, approval, purchase orders, revisions, and supplier records.
- Cost centers have unique codes. Budgets are stored by cost center and fiscal year, with allocated, soft-encumbered, hard-encumbered, and spent amounts and a currency (default PHP).
- Purchase request lines can carry a GL account code. Purchase orders carry supplier, cost center, status, amount, currency, and encumbrance information where present.
- Goods receipt workflows record purchase-order receipt lines, quantities, and inspection/acceptance outcomes. Existing inventory receiving workflows update the inventory ledger; an integration must not write stock balances directly.
- Supplier invoices and invoice lines are recorded in HIMS against a supplier and purchase order, with an auto-generated `hims_invoice_reference`, the supplier's official invoice number/date/amount, and line match status.
- HIMS APIs exist for some procurement and inventory workflows, but the API routes inspected are generally protected by HIMS Sanctum authentication, permissions, device-security middleware, and idempotency middleware. These routes are not automatically suitable for a Finance system-to-system connection.
- No dedicated external General Ledger, Accounts Payable, disbursement, or payment-status connector was found in the inspected API routes.

## Internal PO approval gate

HIMS now routes newly created purchase orders through an internal `Finance Reviewer` approval step before the existing Supply Chain Delegation of Authority (DOA) steps. This applies to direct catalog POs, awarded-RFQ POs, and catalog-PR-to-PO conversions. Existing open PO approval chains receive a Finance step before their next pending decision while preserving already recorded decisions. A Finance Reviewer can inspect and decide only the Finance step; the role cannot issue or dispatch POs. Finance accounts must be provisioned with this role by an authorized HIMS administrator after the team identifies its reviewers.

This internal HIMS approval is separate from any future Finance system integration. It does not post to a General Ledger, authorize budget externally, create vouchers, or update AP/payment status.

## Suggested first integration boundary

Start with a narrow, read-only outbound feed from LOG 1 to Finance. The feed could expose approved purchase-order commitments and receipt/invoice-match evidence. Finance can return its own accounting and payment references/status only after both teams agree on a supported inbound mechanism.

| Information | HIMS source | Candidate fields (confirm with Finance) | Owner/boundary |
| --- | --- | --- | --- |
| Purchase commitment | Approved purchase request / purchase order | PR and PO references, supplier ID, cost-center code, fiscal year, currency, approved amount, line items, approval/status timestamps | HIMS owns procurement approval and PO history; Finance decides whether and how to record the commitment in its books. |
| Receipt evidence | Goods receipt and inspection/acceptance records | GRN reference, PO reference, accepted/rejected quantities by line, acceptance date/status, discrepancy reference | HIMS owns physical receiving, inspection outcome, and inventory posting. Finance consumes accepted evidence under its matching policy. |
| Supplier invoice | Supplier invoice and invoice lines | HIMS invoice reference, supplier ID, official invoice number/date, PO reference, amount/currency, line quantities/prices, match status | HIMS generates the internal invoice reference and records supplier-submitted invoice and match evidence. Finance owns AP validation, accounting, and payment. |
| Finance result (if agreed) | Finance system | Finance document/voucher reference, GL/fund/accounting codes, AP/payment status, paid date/reference, rejection/hold reason code | Finance owns these values. HIMS should store only agreed references/statuses and must not infer payment from a PO or receipt state. |

## Contract decisions needed before implementation

1. **System and owners:** Which Finance product is authoritative? Who owns its API, hosting, staging, support, and approval to issue credentials?
2. **Direction and workflow:** Is Finance only receiving HIMS data, or must HIMS also receive budget decisions, GL assignments, AP status, or payment status? Which event makes a PO/invoice eligible to send?
3. **Identifiers:** Confirm stable Finance IDs and HIMS references for supplier/vendor, cost center, fiscal year, PR, PO, GRN, and invoice. Define crosswalk ownership; do not join records by display names.
4. **Accounting rules:** Confirm chart-of-accounts/fund/project fields, currency and exchange-rate rules, tax/withholding treatment, fiscal calendar, rounding, partial receipts, invoice matching, cancellations, credit notes, and reversals.
5. **Status ownership:** Agree exact status values and transition rules. Define how holds, rejections, duplicate invoices, corrected records, and payment reversals are represented.
6. **Delivery mechanics:** Choose API push, Finance polling, or a queue/file handoff. Define staging URL, authentication, least-privilege scope, rate limits, pagination, idempotency key, retries, acknowledgments, and reconciliation process.
7. **Security and audit:** Use a Finance-specific credential and HTTPS; never reuse the Fleet API key. Agree which staff can view financial fields and what event metadata may be logged. Keep credentials and bank/tax details out of source control, URLs, logs, and chat.
8. **Pilot and acceptance:** Select synthetic staging PO/receipt/invoice cases, expected Finance outcomes, reconciliation owner, and sign-off criteria before production access.

## Implemented Phase 1 Endpoints (Read-Only Outbound)

Base URL (Production): `https://supply.djnrmhs.com/api/v1/integrations/finance`

All routes require `X-API-Key: <finance-shared-secret>` (SHA-256 hex digest stored in `FINANCE_INTEGRATION_API_KEY_SHA256`, separate from the Fleet key), `Accept: application/json`, and share a `60` requests/minute rate limit (`throttle:60,1`).

- `GET /api/v1/integrations/finance/commitments` — Post-approval PO commitments (excludes `draft`, `submitted`, `pending_approval`). Supports `per_page` (`1–100`, default `25`), `updated_since` (ISO-8601/date), `status`, and `cost_center_code`.
- `GET /api/v1/integrations/finance/commitments/{poNumber}` — Single PO commitment lookup by `po_number` (includes PR reference, cost center, ORS/BURS, fund cluster, line-level `gl_account_code`, and quantities).
- `GET /api/v1/integrations/finance/receipts` — Non-draft Goods Receipt Notes (`GRN`) with linked `IAR` inspection/acceptance outcomes and liquidated damages. Supports `per_page`, `updated_since`, and `po_number`.
- `GET /api/v1/integrations/finance/receipts/{grnNumber}` — Single GRN + IAR lookup by `grn_number`.
- `GET /api/v1/integrations/finance/invoices` — Supplier invoices with `hims_invoice_reference`, the supplier's official `invoice_number`, and line-level 3-way match status. Supports `per_page`, `updated_since`, `po_number`, and `status`.
- `GET /api/v1/integrations/finance/invoices/{invoiceNumber}` — Single supplier invoice lookup by `invoice_number`.
- `GET /api/v1/integrations/finance/budgets` — Cost-center budget allocations, soft/hard encumbrances, spent amounts, and available balances. Supports `per_page`, `fiscal_year`, and `cost_center_code`.

## Implemented Phase 2 Endpoints (Inbound Voucher / Payment Status Callbacks)

- `PATCH /api/v1/integrations/finance/commitments/{poNumber}/payment-status` — Records Finance AP/voucher/payment status on an approved/post-approval PO (`ors_burs_number` optionally updated when supplied).
- `PATCH /api/v1/integrations/finance/invoices/{invoiceNumber}/payment-status` — Records Finance AP/voucher/payment status on a `SupplierInvoice` and mirrors the latest Finance status onto its linked `PurchaseOrder`.

Allowed `finance_status` values: `pending_ap`, `voucher_created`, `approved_for_payment`, `paid`, `on_hold`, `reversed`.
- `voucher_number` (or `dv_number` alias) is required when `finance_status` is `voucher_created`, `approved_for_payment`, or `paid` (or reuses the already stored voucher number).
- `paid_amount` (`>= 0.01`) and `paid_at` (`<= now`) are required when `finance_status` is `paid`.
- Optional fields: `gl_reference`, `ors_burs_number`, `currency` (e.g. `PHP`), `payment_method` (e.g. `CHECK`, `EFT`), `payment_reference`, `notes`.
- `paid_amount` accepts numeric values or decimal strings (e.g. `"150000.0000"`).
- Finance timestamps may use any explicit ISO-8601 offset. HIMS compares them as absolute instants at database second precision and emits `paid_at`, `last_synced_at`, and resource timestamps in UTC with a `Z` suffix. Payment methods and currencies are normalized to uppercase, and paid amounts to two-decimal precision before duplicate comparison.
- **Idempotent:** Re-sending the exact current Finance state returns `200 OK` with `"unchanged": true` without writing duplicate `audit_logs`.

## Readiness checklist

- [ ] Finance system, technical owner, business owner, and support contact identified.
- [ ] Read/write direction, authoritative fields, eligible statuses, and accounting rules agreed.
- [ ] Identifier crosswalk and complete field definitions signed off.
- [ ] Staging API/file channel and per-system credentials issued through an approved secret channel.
- [ ] Authentication, access scope, pagination, limits, idempotency, errors, retry, and reconciliation contract documented.
- [ ] Synthetic PO, partial receipt, invoice match/mismatch, cancellation, retry, and duplicate-delivery cases pass in staging.
- [ ] Finance and LOG 1 approve operational monitoring, audit ownership, and production cutover.

## Current limitation

Until Finance provides its system details and agrees on the business rules, the external integration remains documentation and a source-data map. No Finance endpoint, external credential, budget write, ledger posting, invoice sync, or payment-status update should be treated as implemented.
