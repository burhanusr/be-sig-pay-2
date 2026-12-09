# Payment Module Specification

**Status:** ready-for-agent

## Problem Statement

Internal applications like SIG Connect need a single, simple Hosted Payment Page flow where they create a **Payment**, redirect customers to SIG Pay's checkout page to pick (and optionally switch) a **PaymentChannel** belonging to their bound **PaymentGateway**, let SIG Pay handle gateway-specific charge, webhook, redirect, expiry, cancellation, and reconciliation protocols, and return customers to SIG Connect's `redirect_url`. The previous `Payment` module carried Direct API creation, `Simulator` endpoints, legacy `Vendor`/`VendorAccount`/`VendorRoutingService` abstractions, and inconsistent callback paths.

## Solution

Rebuild the `Payment` module around a Hosted-Payment-Page-only flow for **Tenant** applications: S2S payment creation with idempotency and immutable `environment`/`payment_gateway_id` snapshots; a public Hosted Checkout API serving gateway-owned active channels grouped by category and supporting channel switching with best-effort cancel via **PaymentAttempt**; standardized inbound `/api/v1/gateways/{gatewayCode}/webhook` and `/api/v1/gateways/{gatewayCode}/redirect` endpoints; automatic expiration, Tenant cancel, scheduled/manual reconciliation, anomaly detection (`DUPLICATE_PAYMENT`/`LATE_PAYMENT`), and an admin demo payment endpoint.

## User Stories

1. As an internal application backend (SIG Connect), I want to create a **Payment** via `POST /api/v1/payments` with `X-Idempotency-Key`, `externalOrderId`, `amount`, `customer` (`name`, `email`, `phone`), and optional `currency`, `description`, `redirectUrl`, `metadata`, so that I receive a `referenceId`, `checkoutToken`, and `checkoutUrl` to redirect my customer to SIG Pay's Hosted Payment Page.
2. As an internal application backend, I want duplicate `POST /api/v1/payments` retries with the same `X-Idempotency-Key` and identical payload to return `200 OK` with the existing **Payment**, and retries with a different payload to fail with `409 Conflict`, so that network retries never double-bill customers.
3. As an internal application backend, I want `POST /api/v1/payments` to reject missing/invalid customer phone numbers (must be 8–14 non-sequential numeric digits) and missing `redirectUrl` (when `Tenant.redirect_url` is also null) with `422`, so that downstream E2Pay `P04` fraud rejections and broken post-payment redirects are caught immediately.
4. As an internal application backend, I want every created **Payment** to snapshot my **Tenant**'s current `environment` and `payment_gateway_id`, so that later admin changes to my **Tenant** never corrupt in-flight transactions.
5. As an internal application backend, I want to query `GET /api/v1/payments/{referenceId}` and cancel a `PENDING` bill via `POST /api/v1/payments/{referenceId}/cancel` (performing best-effort gateway cancel on any active attempt), so that I can inspect or void unpaid orders.
6. As an end customer on SIG Pay's Hosted Payment Page, I want `GET /api/v1/checkout/{checkoutToken}` to show the payment summary, `redirectUrl`, current `activeAttempt`, and available active **PaymentChannel** options grouped by `category` (`VA`, `QRIS`, `EWALLET`, `OTC`, `CARD`, `IB`, `BNPL`) for the payment's snapshot **PaymentGateway** and amount, so that I can pick how to pay.
7. As an end customer, I want `POST /api/v1/checkout/{checkoutToken}/attempts` with `{ "channelCode": "..." }` to execute a charge against the snapshot **PaymentGateway** and **Environment** and return standardized instruction data (`VA_NUMBER`, `QR_STRING`, `PAYMENT_CODE`, `REDIRECT_URL`, or `FORM_POST`), so that I can complete payment regardless of the underlying gateway.
8. As an end customer who already selected a channel (e.g. BCA VA) but changed my mind while the **Payment** is still `PENDING`, I want to submit another `channelCode` (e.g. QRIS) so that SIG Pay attempts a best-effort cancel on the prior **PaymentAttempt** (`CANCELLED` or `SUPERSEDED`) and issues a new attempt without changing the **Tenant**'s `referenceId`.
9. As an end customer paying via an inline channel (VA, QRIS, OTC), I want the Hosted Payment Page to poll `GET /api/v1/checkout/{checkoutToken}` and receive `status = PAID` alongside `redirectUrl`, so that the frontend can redirect me to SIG Connect's result page automatically once payment settles.
10. As an external **PaymentGateway** (E2Pay), I want to deliver S2S notifications to `POST /api/v1/gateways/{gatewayCode}/webhook` and receive the exact protocol ACK (`CBTOKEN:MPSTATOK` or `200 OK` + `treq=1`), while SIG Pay logs the raw **GatewayWebhook**, verifies signature/gateway/amount/currency, locks and updates **PaymentAttempt** and **Payment**, and emits `PaymentStatusChanged` after commit.
11. As an end customer returning from a redirect/Hosted Credit Card flow on E2Pay, I want E2Pay's browser redirect to hit `GET|POST /api/v1/gateways/{gatewayCode}/redirect` so SIG Pay verifies `skey`, sends `treq=1` ACK, and redirects me via `303 GET` to SIG Connect's `redirect_url` (`?referenceId=...&externalOrderId=...&status=...`) when `PAID`/terminal, or back to SIG Pay's Hosted Payment Page when the **Payment** is still `PENDING` so I can choose another channel.
12. As a finance or operations staff member, I want late or duplicate `PAID` webhooks (on an already `PAID` payment from another attempt, or on an `EXPIRED`/`CANCELLED`/`FAILED` payment) to preserve the **Payment** status, mark the attempt `PAID`, and set `anomaly_flag` (`DUPLICATE_PAYMENT` or `LATE_PAYMENT`), so that anomalies are surfaced safely without corrupting accounting state.
13. As an operations system, I want a scheduled command every minute to expire `PENDING` payments past `expires_at` (`EXPIRED` + emit `PaymentStatusChanged`) and a scheduled command every 5 minutes to reconcile stuck `PENDING` attempts via `checkStatus()`, so that stale or missed-webhook transactions converge reliably.
14. As an `operator` or `super_admin`, I want to inspect payments and **GatewayWebhook** audit logs, trigger manual reconciliation via `POST /api/v1/admin/payments/{id}/sync`, and create a sandbox test payment via `POST /api/v1/admin/payments/demo` returning a real `checkoutUrl`, so that I can monitor, troubleshoot, and test E2Pay Sandbox without running SIG Connect.

## Implementation Decisions

- **No Direct API & No Simulator:** Remove `paymentChannel` creation option from `POST /api/v1/payments`, remove `/api/v1/checkout/{token}/simulate`, and remove `VendorRoutingService` (routing resolves directly from `Payment.payment_gateway_id` snapshot).
- **Database schema:**
  - `payments`: `id` (UUID PK), `tenant_id` (FK → `tenants.id`), `payment_gateway_id` (FK → `payment_gateways.id`, snapshot), `environment` (string cast to `Environment`, snapshot), `reference_id` (unique `PAY-{ULID}`), `external_order_id`, `idempotency_key` (unique `(tenant_id, idempotency_key)`), `idempotency_hash`, `checkout_token` (unique random 64-char token), `amount` (bigint unsigned), `currency` (string, default `IDR`), `description` (nullable string), `status` (`PaymentStatus`: `PENDING`, `PAID`, `EXPIRED`, `CANCELLED`, `FAILED`, `REFUNDED`), `anomaly_flag` (nullable `PaymentAnomalyFlag`: `DUPLICATE_PAYMENT`, `LATE_PAYMENT`), `customer_name`, `customer_email`, `customer_phone`, `metadata` (nullable JSON), `redirect_url` (non-null string resolved from request or tenant default), `expires_at` (timestamp), `paid_at` (nullable timestamp), timestamps.
  - `payment_attempts`: `id` (UUID PK), `payment_id` (FK → `payments.id`), `payment_gateway_id` (FK → `payment_gateways.id`), `payment_channel_id` (FK → `payment_channels.id`), `gateway_order_id` (unique `ATT-{ULID}`, 30 chars `<= 32`), `gateway_reference_id` (nullable string), `channel_code` (string snapshot of `payment_channels.code`), `amount` (bigint unsigned), `currency` (string), `status` (`PaymentAttemptStatus`: `PENDING`, `PAID`, `FAILED`, `EXPIRED`, `CANCELLED`, `SUPERSEDED`), `instruction_type` (`VA_NUMBER`, `QR_STRING`, `PAYMENT_CODE`, `REDIRECT_URL`, `FORM_POST`), `instruction_payload` (JSON), `raw_gateway_response` (nullable JSON), `expires_at` (timestamp), `paid_at` (nullable timestamp), `cancelled_at` (nullable timestamp), timestamps.
  - `gateway_webhooks`: `id` (UUID PK), `payment_attempt_id` (nullable FK → `payment_attempts.id`), `gateway_code` (string), `gateway_order_id` (nullable string), `signature_valid` (boolean), `headers` (JSON), `payload` (JSON), `processing_status` (`PROCESSED`, `IGNORED`, `DUPLICATE`, `FAILED`), `note` (nullable string), timestamps.
- **Webhook & Redirect URLs sent to gateways:**
  - Outbound `charge()` passes SIG Pay's canonical inbound endpoints: `webhookUrl = url("/api/v1/gateways/{$gateway->code}/webhook")` and `redirectUrl = url("/api/v1/gateways/{$gateway->code}/redirect")`.
- **Concurrency & transaction safety:**
  - All status transitions (webhook, redirect, reconciliation, expiry, cancel) lock `Payment` and `PaymentAttempt` rows with `lockForUpdate()` inside `DB::transaction(...)` and dispatch `PaymentStatusChanged` strictly inside `DB::afterCommit(...)`.
- **Redirect target logic on `/api/v1/gateways/{gatewayCode}/redirect` (ADR 0005):**
  - If `Payment.status` is `PAID`, `EXPIRED`, `CANCELLED`, or `FAILED` → `303 See Other` (`GET`) to `Payment.redirect_url` appending `referenceId`, `externalOrderId`, and `status` query params (preserving existing query params on `redirect_url`).
  - If `Payment.status` is still `PENDING` (e.g. card declined or user clicked Cancel on gateway) → `303 See Other` (`GET`) back to SIG Pay's Hosted Payment Page (`checkoutUrl`) with optional failure/cancel query hint so the customer can select another channel.
- **Admin Demo Payment (`POST /api/v1/admin/payments/demo`):**
  - Accepts `tenantId`, `amount`, optional `externalOrderId`, `description`, `customer`, `redirectUrl`; requires the target `Tenant` to be active and currently in `sandbox` environment (`403`/`422` if `production`), and creates a standard Hosted Checkout `Payment` returning `checkoutUrl`.

## Testing Decisions

- **Testing seams:**
  - S2S API seam: Feature tests for `POST /api/v1/payments`, `GET /api/v1/payments/{referenceId}`, and `POST /api/v1/payments/{referenceId}/cancel` covering HMAC auth, idempotency replay (`200`) & conflict (`409`), phone & `redirectUrl` validation (`422`), gateway readiness enforcement, and Tenant environment/gateway snapshot isolation after Tenant updates.
  - Hosted Checkout seam: Feature tests for `GET /api/v1/checkout/{token}` and `POST /api/v1/checkout/{token}/attempts` with `Http::fake()` covering category grouping, amount filtering, channel selection (Direct Server VA/QRIS + Hosted CC `FORM_POST`), channel switching with best-effort cancel (`CANCELLED` vs `SUPERSEDED`), and expiry enforcement.
  - Inbound Gateway seam: Feature tests for `POST /api/v1/gateways/{code}/webhook` and `GET|POST /api/v1/gateways/{code}/redirect` covering valid/invalid `skey`, cross-gateway mismatch rejection, amount/currency mismatch rejection, idempotent duplicate callbacks, `DUPLICATE_PAYMENT`/`LATE_PAYMENT` anomaly flags, `PaymentStatusChanged` event dispatch, and `303` redirect routing (Tenant `redirect_url` vs back to Hosted Payment Page when `PENDING`).
  - Operations & Admin seam: Feature tests for expiry command, reconciliation command, manual `POST /api/v1/admin/payments/{id}/sync`, `POST /api/v1/admin/payments/demo`, `GET /api/v1/admin/payments*`, and `GET /api/v1/admin/gateway-webhooks`.
- **Modules tested:** `Payment`.
- **Prior art:** Existing `Payment` feature test suites with SQLite `:memory:`, `Http::fake()`, and `Event::fake()`.

## Out of Scope

- Direct API payment creation from internal applications.
- `Simulator` vendor or `/simulate` checkout endpoint.
- Post-payment refund execution (`PAID → REFUNDED`).

## Further Notes

Fix the legacy bug where `HostedCheckoutService` previously built a mismatched `/api/v1/webhooks/...` callback URL; all outbound `charge()` calls must consistently generate `/api/v1/gateways/{gatewayCode}/webhook` and `/api/v1/gateways/{gatewayCode}/redirect`.
