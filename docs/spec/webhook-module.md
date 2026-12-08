# Webhook Module Specification

> **Status:** Implemented  
> **Module:** `Webhook`  
> **Related Docs:** [PRD.md](../PRD.md) · [GLOSSARY.md](../GLOSSARY.md) · [ARCHITECTURE.md](../ARCHITECTURE.md) · [API_CONTRACT.md](../API_CONTRACT.md) · [CODE_STYLE.md](../CODE_STYLE.md) · [ADR 0003](../adr/0003-api-error-contract-and-exception-handling.md)

## Problem Statement

Internal PT Saraswanti Indo Genetech applications (**Tenant**) rely on timely, tamper-evident outbound notifications whenever a **Payment** transitions to a terminal state (`PAID`, `EXPIRED`, `CANCELLED`, or `FAILED`) so they can fulfill orders or release inventory without polling SIG Pay continuously. Without a dedicated asynchronous `Webhook` module with signed environment-isolated payloads, exponential backoff retries persisted on a single **WebhookDelivery** record, response size protection, and an operational retry API, transient **Tenant** downtime would cause lost notifications, synchronous HTTP calls would slow down inbound vendor callbacks, and operations staff would have no audit trail or manual recovery path.

## Solution

Build the `Webhook` module to listen asynchronously to `PaymentStatusChanged` events emitted by `Payment`, create a single auditable **WebhookDelivery** record per status event when the **Tenant** has configured an environment-matching webhook URL, deliver HMAC-SHA256 signed JSON payloads via queued jobs with up to 5 exponential backoff attempts (`1m, 5m, 30m, 2h, 6h`), expose Admin Portal inspection and manual retry endpoints, and wire read-only `webhookDeliveries` summaries into Admin **Payment** detail responses.

## User Stories

### Event Listening & Delivery Creation
1. As an internal **Tenant** backend, I want SIG Pay to automatically enqueue an outbound **WebhookDelivery** whenever my **Payment** transitions to `PAID` (`payment.paid`), `EXPIRED` (`payment.expired`), `CANCELLED` (`payment.cancelled`), or `FAILED` (`payment.failed`), so that my application receives real-time payment outcomes without polling.
2. As an internal **Tenant** backend that has not configured a `sandbox_webhook_url` or `prod_webhook_url` (or chooses polling-only integration), I want `PaymentStatusChanged` events for that environment to be skipped cleanly with an informational log—without creating a `FAILED` **WebhookDelivery** record or enqueueing a job—so that operations dashboards are not polluted with false failures.
3. As a system architect, I want `PaymentStatusChanged` events for non-webhookable statuses (such as `PENDING` or `REFUNDED` in Phase 1) to be ignored cleanly by the listener, so that unexpected events never trigger invalid deliveries.
4. As an internal **Tenant** backend, I want each **WebhookDelivery** payload to follow the strict `camelCase` contract (`event`, `referenceId`, `externalOrderId`, `environment`, `amount`, `currency`, `status`, `paymentChannel`, `paidAt`, `timestamp`), where `paymentChannel` reflects the paid attempt (or latest attempt if unpaid, or `null` if no channel was selected before expiry/cancellation), so that payload parsing is uniform across all events.

### Queued Outbound Delivery, Signing, & Exponential Backoff Retry
5. As a security-compliant **Tenant** backend, I want every outbound webhook HTTP `POST` request to include `X-Webhook-Event`, a fresh `X-Webhook-Timestamp` (current Unix seconds at send time), and a fresh `X-Webhook-Signature` computed via `TenantService::signOutboundWebhook()` using the secret key matching `Payment.environment` (`sandbox` vs. `production`), so that both initial sends and delayed/manual retries always pass anti-replay timestamp checks and work seamlessly after key rotation.
6. As a reliability engineer, I want outbound HTTP calls to enforce the configured timeout (`sigpay.webhook.timeout_seconds`, default `10` seconds), disable HTTP redirects (`withoutRedirecting()`), and optionally enforce private-IP blocking via `sigpay.webhook.block_private_ips` (default `false` so internal SIG intranet servers remain reachable), so that misconfigured or malicious targets cannot stall queue workers or abuse redirects.
7. As a reliability engineer, I want any HTTP `2xx` response from the **Tenant** to mark the **WebhookDelivery** as `SUCCESS` (recording `http_status`, truncated `response_body`, `attempt_count`, latest `signature`, and clearing `next_retry_at`), completing the delivery cleanly.
8. As a reliability engineer, I want any non-`2xx` HTTP response, connection error, or timeout during automatic delivery to increment `attempt_count` on the **same** **WebhookDelivery** record, capture `http_status` (`null` on network errors) and `response_body` truncated safely to a maximum of `4000` characters, and—while `attempt_count < max_attempts` (`5`)—keep `status = PENDING`, set `next_retry_at`, and reschedule the job using `sigpay.webhook.backoff_seconds` (`60, 300, 1800, 7200, 21600`).
9. As a reliability engineer, I want a **WebhookDelivery** whose automatic attempts reach `max_attempts` (`5`) without a `2xx` response to be marked `FAILED` with `next_retry_at = null`, so that operations staff can inspect the failure and retry manually once the **Tenant** recovers.

### Admin Inspection, Manual Retry, & Payment Detail Wiring
10. As an admin with `webhooks.view`, I want `GET /api/v1/admin/webhook-deliveries` with pagination, filters (`tenantId`, `paymentId`, `status`, `event`), keyword `search` (matching `target_url` or `payment.reference_id`), sorting (`createdAt`, `updatedAt`, `attemptCount`, `status`), and eager-loaded `tenant` and `payment` summaries, so that I can monitor and diagnose outbound webhook deliveries.
11. As an `operator` or `super_admin` with `webhooks.retry`, I want `POST /api/v1/admin/webhook-deliveries/{id}/retry` to retry a `FAILED` **WebhookDelivery** on the **same** record—refreshing `target_url` from `TenantService::resolveWebhookUrl()` (throwing `422 TENANT_WEBHOOK_URL_NOT_CONFIGURED` if currently unset), setting `status = PENDING` and `next_retry_at = null`, and dispatching a single immediate delivery attempt that increments cumulative `attempt_count` and transitions directly to `SUCCESS` or `FAILED` without looping through another 5-attempt backoff schedule—so that I get immediate feedback after fixing a **Tenant** outage, URL typo, or secret rotation.
12. As an `operator` or `super_admin`, I want calling manual retry on a `SUCCESS` delivery to be rejected with `409 WEBHOOK_ALREADY_SUCCEEDED` and on an in-flight `PENDING` delivery to be rejected with `409 WEBHOOK_DELIVERY_IN_PROGRESS`, so that duplicate notifications are prevented.
13. As a `viewer` without `webhooks.retry`, I want read access to `GET /api/v1/admin/webhook-deliveries` while receiving `403 FORBIDDEN` on `POST /api/v1/admin/webhook-deliveries/{id}/retry`, so that RBAC boundaries remain enforced.
14. As an admin viewing `GET /api/v1/admin/payments/{id}` (`payments.view`), I want the response to include a read-only `webhookDeliveries` summary list (`id`, `event`, `targetUrl`, `status`, `httpStatus`, `attemptCount`, `nextRetryAt`, `updatedAt`) for that **Payment**, so that I can verify both payment settlement and tenant notification status in one screen.

## Implementation Decisions

### Module Scope, Folder Discipline, & Dependencies
- Strictly follows `CODE_STYLE.md`: **no `DTOs/` folder and no `Data/` folder** inside `Modules/Webhook/app/`. Uses only standard module folders: `Enums` (`WebhookDeliveryStatus`, `WebhookEvent`), `Models` (`WebhookDelivery`), `Listeners` (`EnqueueWebhookOnPaymentStatusChanged`), `Jobs` (`DeliverTenantWebhookJob`), `Services` (`WebhookDeliveryService`), and `Http/{Controllers,Requests,Resources}` (`WebhookDeliveryController`, `IndexWebhookDeliveryRequest`, `WebhookDeliveryResource`).
- One-way dependency direction: `Webhook → Tenant`, `Webhook → Payment` (listening to `PaymentStatusChanged` and reading `Payment` / `PaymentAttempt` via Eloquent). Pragmatic cross-module read-only `hasMany` relation (`webhookDeliveries()`) is added to `Payment` for `GET /api/v1/admin/payments/{id}` per `ARCHITECTURE.md` rule #4 (no cross-module mutations).
- All operational configuration lives centrally in `config/sigpay.php` under `sigpay.webhook`: `timeout_seconds` (`SIGPAY_WEBHOOK_TIMEOUT_SECONDS=10`), `max_attempts` (`SIGPAY_WEBHOOK_MAX_ATTEMPTS=5`), `backoff_seconds` (`[60, 300, 1800, 7200, 21600]`), and `block_private_ips` (`SIGPAY_WEBHOOK_BLOCK_PRIVATE_IPS=false`). Zero `env()` calls inside module code.

### Database Schema (`webhook_deliveries` Table, UUID PK, SQLite/MySQL Parity)
- `id`: UUID primary key (`HasUuids`).
- `payment_id`: UUID FK → `payments.id` (`restrictOnDelete()`), indexed.
- `tenant_id`: UUID FK → `tenants.id` (`restrictOnDelete()`), indexed.
- `event`: string (`payment.paid`, `payment.expired`, `payment.cancelled`, `payment.failed`), cast to `WebhookEvent` backed enum, indexed.
- `target_url`: string (`max:2048`).
- `payload`: `json` (cast to `array`).
- `signature`: nullable string (`max:64`, updated on every send attempt).
- `http_status`: nullable unsigned small integer.
- `response_body`: nullable text (always truncated safely to `<= 4000` characters).
- `attempt_count`: unsigned integer, default `0`.
- `next_retry_at`: nullable timestamp, indexed.
- `status`: string (`PENDING`, `SUCCESS`, `FAILED`), cast to `WebhookDeliveryStatus` backed enum, indexed.
- `timestamps` (`created_at`, `updated_at`).
- Composite unique constraint on `(payment_id, event)` so duplicate event dispatches cannot create duplicate delivery records for the same status event.

### Event Listener & Queued Job Execution
- `EventServiceProvider` in `Modules/Webhook` registers `PaymentStatusChanged::class => [EnqueueWebhookOnPaymentStatusChanged::class]`.
- `EnqueueWebhookOnPaymentStatusChanged` delegates to `WebhookDeliveryService::enqueueForPaymentStatusChanged($payment, $newStatus)`:
  - Maps `PaymentStatus` to `WebhookEvent` (returns early for unmapped statuses).
  - Resolves target URL via `TenantService::resolveWebhookUrl($tenant, $payment->environment)`; if `null`, logs an informational skip and returns without creating a record.
  - Resolves `paymentChannel` from the `PAID` attempt (or latest attempt if none is `PAID`, or `null`).
  - Creates (or idempotently reuses via `(payment_id, event)`) one `WebhookDelivery` record with `status = PENDING` and dispatches `DeliverTenantWebhookJob($delivery->id, isManualRetry: false)`.
- `DeliverTenantWebhookJob` (`ShouldQueue`) delegates execution to `WebhookDeliveryService::deliver($deliveryId, $isManualRetry)`:
  - Reloads the `WebhookDelivery` with `payment` and `tenant`; returns immediately if already `SUCCESS`.
  - Validates URL scheme (`http`/`https`) and—when `config('sigpay.webhook.block_private_ips')` is `true`—rejects private/reserved IPs before sending.
  - Serializes `payload` deterministically (`json_encode`), generates fresh `timestamp = time()`, signs via `TenantService::signOutboundWebhook($tenant, $payment->environment, $timestamp, $rawJsonBody)`, and sends `POST` with `withoutRedirecting()`, `timeout(config('sigpay.webhook.timeout_seconds', 10))`, `Content-Type: application/json`, `X-Webhook-Event`, `X-Webhook-Timestamp`, and `X-Webhook-Signature`.
  - On HTTP `2xx`: updates `attempt_count + 1`, `signature`, `http_status`, truncated `response_body`, `next_retry_at = null`, `status = SUCCESS`.
  - On non-`2xx` or transport/SSRF failure: increments `attempt_count`, records `signature`, `http_status` (`null` on exception), truncated `response_body` (max `4000` chars). If `!$isManualRetry` and `attempt_count < max_attempts`, computes backoff delay from `config('sigpay.webhook.backoff_seconds')`, sets `status = PENDING` and `next_retry_at = now()->addSeconds($delay)`, and re-dispatches `DeliverTenantWebhookJob($delivery->id, false)->delay($delay)` (keeping job control deterministic across `sync` and `redis` queue drivers); otherwise sets `status = FAILED` and `next_retry_at = null`.

### Admin API Surface (`/api/v1/admin/webhook-deliveries`, `auth:sanctum`)
- `GET /api/v1/admin/webhook-deliveries` (`can:webhooks.view`): Paginated `Resource::collection($paginator)->response()->getData(true)` envelope with filters (`tenantId`, `paymentId`, `status`, `event`), `search` (`target_url` or `payment.reference_id`), and `sortField` (`createdAt`, `updatedAt`, `attemptCount`, `status`) + `sortDirection`. Eager-loads `tenant` and `payment` summaries (zero secrets).
- `POST /api/v1/admin/webhook-deliveries/{id}/retry` (`can:webhooks.retry`): Rejects `SUCCESS` (`409 WEBHOOK_ALREADY_SUCCEEDED`) and `PENDING` (`409 WEBHOOK_DELIVERY_IN_PROGRESS`); refreshes `target_url` via `TenantService::resolveWebhookUrl()` (throws `422 TENANT_WEBHOOK_URL_NOT_CONFIGURED` if `null`); sets `status = PENDING`, `next_retry_at = null`; dispatches `DeliverTenantWebhookJob($delivery->id, isManualRetry: true)`; returns refreshed `WebhookDeliveryResource`.
- `GET /api/v1/admin/payments/{id}` (`can:payments.view`): Eager-loads `webhookDeliveries` (ordered latest first) and renders summary items (`id`, `event`, `targetUrl`, `status`, `httpStatus`, `attemptCount`, `nextRetryAt`, `updatedAt`) inside `AdminPaymentResource`.

## Testing Decisions

- **What Makes a Good Test**: Verify observable external contracts—event listener trigger from real `PaymentStatusChanged` flows, exact HTTP outbound headers (`X-Webhook-Event`, fresh `X-Webhook-Timestamp`, verifiable HMAC-SHA256 `X-Webhook-Signature` isolated per `sandbox`/`production` secret), `withoutRedirecting()`, `response_body` truncation, 1-record backoff retry schedule up to `FAILED`, Admin API `camelCase` envelopes, ADR 0003 `errorCode`s, RBAC, and `GET /api/v1/admin/payments/{id}` `webhookDeliveries` summary—on real SQLite `:memory:` (`RefreshDatabase`) using Laravel `Http::fake()` and `Queue::fake()`. Never mock Eloquent models or internal module services.
- **Testing Seams**:
  1. **Event → Listener → Job Delivery Seam (`Http::fake()` & `Queue::fake()`)**:
     - End-to-end tests firing `PaymentStatusChanged` (including via a real Sandbox `/simulate` or callback `PAID` flow) confirming `WebhookDelivery` creation, `DeliverTenantWebhookJob` dispatch, exact JSON body fields (`paymentChannel` from paid attempt vs. `null` when none selected), and valid HMAC-SHA256 signatures matching `sandbox_secret_key` vs. `prod_secret_key`.
     - Clean skip when tenant webhook URL for that environment is `null` (0 records, 0 jobs).
     - Automatic retry progression on non-`2xx` / connection timeout: increments `attempt_count` on the same record, sets `next_retry_at` per `backoff_seconds`, truncates oversized `response_body` to `<= 4000` chars, marks `FAILED` after 5th attempt, and respects `sigpay.webhook.block_private_ips` when toggled `true`.
  2. **Admin HTTP API Seam (`/api/v1/admin/webhook-deliveries*` & `/api/v1/admin/payments/{id}`)**:
     - Feature tests authenticating `super_admin`, `operator`, `viewer`, and inactive users verifying pagination, filters, search, sorting, RBAC (`403` for `viewer` on `/retry`), `409 WEBHOOK_ALREADY_SUCCEEDED` and `409 WEBHOOK_DELIVERY_IN_PROGRESS` guards, `422 TENANT_WEBHOOK_URL_NOT_CONFIGURED`, URL refresh + fresh signature after key rotation on manual retry (1 attempt, cumulative `attempt_count`), and `webhookDeliveries` appearing in `GET /api/v1/admin/payments/{id}`.
- **Prior Art**: Follows the feature-test conventions established in `Modules/Auth`, `Modules/Vendor`, `Modules/Tenant`, and `Modules/Payment`.

## Out of Scope

- Per-**Tenant** custom retry schedules or custom webhook HTTP headers.
- Webhook event subscriptions / filtering per **Tenant** (all 4 payment lifecycle events are delivered when a webhook URL is configured).
- Bulk retry-all-failed endpoint or automated dead-letter queue alerting emails/Slack integrations.
- Outbound `payment.refunded` event (deferred until Phase 2 refund flows).

## Further Notes

- Upon completing implementation and verification of this module, update [sig-pay.postman_collection.json](../../sig-pay.postman_collection.json) with the `Webhook` Admin endpoints, update this spec's status to `Implemented`, and check off **`Webhook`** (`[x]`, **Done**) in [PRD.md](../PRD.md) (completing 5 of 5 Phase 1 modules).
