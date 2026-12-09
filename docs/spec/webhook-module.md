# Webhook Module Specification

**Status:** ready-for-agent

## Problem Statement

Internal applications like SIG Connect cannot rely solely on customer browser redirects to know when a **Payment** has settled—especially for asynchronous channels like Virtual Account, QRIS, and Retail OTC where customers pay via mobile banking after closing the checkout page. SIG Pay must reliably deliver signed server-to-server notifications to each **Tenant**'s `webhook_url`, retry transient failures automatically without duplicating delivery records, and let operations staff inspect logs and manually retry failed deliveries.

## Solution

Align the `Webhook` module with the redesigned `Gateway`, `Tenant`, and `Payment` vocabulary: listen for `PaymentStatusChanged` events dispatched after database commit, persist one **WebhookDelivery** record per payment status event, deliver HMAC-SHA256 signed JSON payloads (including `gatewayCode` and `channelCode`) to `tenant.webhook_url` via a Redis-backed queue worker with 5-attempt exponential backoff, and expose Admin API endpoints for inspecting delivery history and triggering manual retries.

## User Stories

1. As an internal application backend (SIG Connect), I want SIG Pay to send a signed `POST` request to my configured `webhook_url` whenever a **Payment** transitions to `PAID`, `EXPIRED`, `CANCELLED`, or `FAILED`, so that my order database stays accurate even if the customer closes their browser.
2. As an internal application backend, I want every outbound webhook request to include `X-Webhook-Event`, `X-Webhook-Timestamp`, and `X-Webhook-Signature` (`HMAC-SHA256` signed with my **Tenant** `secret_key` over `{timestamp}.{rawJsonBody}`), so that I can cryptographically verify the notification came from SIG Pay.
3. As an internal application backend, I want the outbound webhook payload to include canonical identifiers (`event`, `referenceId`, `externalOrderId`, `environment`, `gatewayCode`, `amount`, `currency`, `status`, `channelCode`, `paidAt`, `timestamp`), so that I can reconcile my order without querying gateway-specific concepts.
4. As an operations system, I want **Tenant** records without a configured `webhook_url` to skip queuing an outbound webhook cleanly without raising errors, so that redirect-only test tenants do not pollute failed job queues.
5. As an operations system, I want failed or timed-out deliveries (non-2xx or network error) to retry automatically up to 5 times with exponential backoff (1m, 5m, 30m, 2h, 6h) on the same **WebhookDelivery** record, so that temporary downtime in SIG Connect recovers automatically.
6. As an admin user with `webhooks.view`, I want to list and filter **WebhookDelivery** records by `tenantId`, `paymentId`, and `status`, so that I can audit delivery attempts, HTTP status codes, and response snippets.
7. As an `operator` or `super_admin` with `webhooks.retry`, I want to manually re-queue a `FAILED` **WebhookDelivery** via `POST /api/v1/admin/webhook-deliveries/{id}/retry` (resetting its status to `PENDING` on the same record), so that I can replay missed notifications once SIG Connect recovers.
8. As a `viewer`, I want attempts to trigger manual webhook retries to be rejected with `403 Forbidden`, so that read-only users cannot trigger outbound traffic.

## Implementation Decisions

- **Database schema (`webhook_deliveries`):** `id` (UUID PK), `payment_id` (UUID FK → `payments.id`), `tenant_id` (UUID FK → `tenants.id`), `event` (`WebhookEvent`: `payment.paid`, `payment.expired`, `payment.cancelled`, `payment.failed`), `target_url` (string), `payload` (JSON), `signature` (string), `http_status` (nullable int), `response_body` (nullable text, truncated safely for storage), `attempt_count` (int unsigned, default 0), `next_retry_at` (nullable timestamp), `status` (`WebhookDeliveryStatus`: `PENDING`, `SUCCESS`, `FAILED`), timestamps.
- **Payload vocabulary update:** Replace legacy `paymentChannel` field with `gatewayCode` (from `Payment.paymentGateway.code`) and `channelCode` (from paid/latest `PaymentAttempt.channel_code`, nullable if expired/cancelled before any attempt).
- **Event listener & signing:**
  - `EnqueueWebhookOnPaymentStatusChanged` handles `PaymentStatusChanged`, resolves `webhook_url` and signature via `TenantService` (never accessing raw secrets directly), creates 1 `WebhookDelivery` (`PENDING`), and dispatches `DeliverTenantWebhookJob`.
- **Retry policy & manual retry:**
  - Backoff schedule `[60, 300, 1800, 7200, 21600]` seconds (5 attempts max) on the same `WebhookDelivery` record; marks `SUCCESS` on HTTP 2xx or `FAILED` once max attempts are exhausted.
  - Manual retry (`POST /api/v1/admin/webhook-deliveries/{id}/retry`) rejects `SUCCESS` or already-`PENDING` deliveries with `409 Conflict`, resets `status = PENDING` and `next_retry_at = null` on the existing record, and re-dispatches `DeliverTenantWebhookJob`.
- **Admin API surface (`/api/v1/admin/webhook-deliveries`, `auth:sanctum`):**
  - `GET /api/v1/admin/webhook-deliveries` (`webhooks.view`) — paginated list filtered by `tenantId`, `paymentId`, `status`.
  - `POST /api/v1/admin/webhook-deliveries/{id}/retry` (`webhooks.retry`).

## Testing Decisions

- **Testing seams:**
  - Event-to-HTTP delivery seam: Feature tests dispatching `PaymentStatusChanged` with `Http::fake()` verifying HMAC signature accuracy, updated `gatewayCode`/`channelCode` payload fields, `2xx` → `SUCCESS`, non-2xx/timeout retry scheduling up to 5 attempts → `FAILED`, and clean skip when `tenant.webhook_url` is null.
  - Admin HTTP seam: Feature tests for `/api/v1/admin/webhook-deliveries` filtering, manual retry state transition (`FAILED` → `PENDING` → `SUCCESS`), `409` rejection on non-retryable statuses, and RBAC enforcement.
  - End-to-end integration seam: Feature test covering E2Pay inbound `/api/v1/gateways/e2pay_default/webhook` → `Payment` marked `PAID` → signed outbound **WebhookDelivery** sent to SIG Connect's `webhook_url`.
- **Modules tested:** `Webhook` (and integration seam with `Payment` and `Tenant`).
- **Prior art:** Existing `Webhook` engine, admin API, and end-to-end feature tests.

## Out of Scope

- Per-event webhook URL routing (one `webhook_url` per **Tenant** receives all payment status events).
- Custom tenant-defined retry backoff schedules or dead-letter webhook alerts.

## Further Notes

Ensure `PaymentStatusChanged` is always dispatched inside `DB::afterCommit(...)` in the `Payment` module so queued workers never read uncommitted payment rows.
