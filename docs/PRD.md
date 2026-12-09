# Product Requirements Document (PRD) — SIG Pay (`be-sig-pay-2`)

> **Status:** Active (Architecture Reset — Ready for Refactor Execution)  
> **Document Role:** Single source of truth for product scope, module delivery progress, and Phase 1 release readiness.  
> **Technical References:** [GLOSSARY.md](./GLOSSARY.md) · [ARCHITECTURE.md](./ARCHITECTURE.md) · [API_CONTRACT.md](./API_CONTRACT.md) · [CODE_STYLE.md](./CODE_STYLE.md) · [ADRs](./adr/) · [E2Pay Protocol](./gateway/E2PAY.md)

---

## 1. Product Vision & Objectives

SIG Pay (`be-sig-pay-2`) is the centralized internal payment gateway management backend for **PT Saraswanti Indo Genetech**. It connects internal SIG applications (**Tenant**, such as SIG Connect) to third-party payment gateways (**PaymentGateway**, starting with E2Pay and ready for Midtrans/Xendit) behind a single **Hosted Payment Page** API surface and a single outbound **WebhookDelivery** contract.

### Core Objectives (Phase 1)
1. **Single Hosted Payment Page Surface for Internal Apps:** Every **Tenant** integrates once via authenticated S2S HMAC APIs to create a **Payment**, redirects customers to SIG Pay's Hosted Payment Page (rendered by `fe-sig-pay-2`), receives signed S2S **WebhookDelivery** updates on its `webhook_url`, and receives customers back at its `redirect_url`.
2. **Server-Managed Payment Gateways & Gateway-Owned Channels:** Each **PaymentGateway** represents one merchant account covering both `sandbox` and `production`, configured strictly on the server (`.env` + config/seeder, [ADR 0001](./adr/0001-server-managed-payment-gateways.md)). Each gateway owns its own **PaymentChannel** list with standardized UI metadata ([ADR 0002](./adr/0002-gateway-owned-payment-channels.md)), and admins can toggle `is_active` operationally.
3. **Flexible Tenant Binding with Safe In-Flight Snapshots:** Each **Tenant** represents one internal application bound to one active **PaymentGateway** and a mutable **Environment** (`sandbox` or `production`), while every **Payment** snapshots `environment` and `payment_gateway_id` on creation ([ADR 0004](./adr/0004-mutable-tenant-environment-with-payment-snapshots.md)).
4. **Channel Switching & Zero Cardholder Data Scope:** Separating **Payment** and **PaymentAttempt** lets customers freely switch channels while `PENDING` via best-effort cancel ([ADR 0003](./adr/0003-separate-payment-and-payment-attempt.md)). For E2Pay, non-card channels use Direct Server 1.4.0 and `CREDIT_CARD` uses E2Pay Hosted Payment Page (zero PAN/CVV on SIG Pay), with browser redirects proxied through SIG Pay backend ([ADR 0005](./adr/0005-proxy-gateway-browser-redirects-through-backend.md)).
5. **Operational Resilience:** Automatic expiration, Tenant cancel, scheduled & manual status reconciliation (`checkStatus`), `DUPLICATE_PAYMENT`/`LATE_PAYMENT` anomaly detection, admin demo payments, and 5-attempt exponential-backoff webhook delivery with manual retry.

---

## 2. Actors & Consumers

| Actor | Role in SIG Pay | Primary Surface |
|---|---|---|
| **Internal Application Backend (`Tenant`)** | Creates, queries, and cancels **Payment** records; receives signed outbound **WebhookDelivery** notifications at `webhook_url`. | S2S API (`/api/v1/payments/*`, protected by `tenant.signature`) |
| **End Customer** | Views payment details on Hosted Payment Page (`fe-sig-pay-2`), picks or switches **PaymentChannel**, completes payment, and lands on **Tenant** `redirect_url`. | Public Hosted Checkout API (`/api/v1/checkout/*`) |
| **External Payment Gateway (`PaymentGateway`)** | Executes charges (`e2pay_default`, later `midtrans`, `xendit`), sends S2S **GatewayWebhook** notifications, and redirects browsers on redirect/CC flows. | Inbound Gateway API (`/api/v1/gateways/{gatewayCode}/webhook`, `/redirect`) |
| **Admin Portal Staff (`super_admin`, `operator`, `viewer`)** | Manages **Tenant** records & S2S keys, toggles `is_active` on **PaymentGateway** & **PaymentChannel**, monitors payments/webhooks, runs demo payments/reconciliation, and retries outbound webhooks per RBAC. | Admin Portal API (`/api/v1/auth/*`, `/api/v1/admin/*`) |

---

## 3. Module Delivery Tracker

Modules follow a strictly unidirectional dependency order: `Auth` → `Gateway` → `Tenant` → `Payment` → `Webhook`.  
**Update rule:** Mark a module `[x]` (`Done`) only when all items in Section 4 (*Module Done Criteria*) are satisfied under the redesigned architecture.

| Done | Order | Module | Depends On | Status | Specification | Core Deliverables |
|---|---|---|---|---|---|---|
| [x] | 1 | **`Auth`** | — | **Done** | [auth-module.md](./spec/auth-module.md) | Existing Sanctum login, SVG CAPTCHA, lockout, SSO readiness, and 3-role Gate RBAC updated to `gateways.view` / `gateways.manage`. |
| [x] | 2 | **`Gateway`** | `Auth` | **Done** | [gateway-module.md](./spec/gateway-module.md) | Replaces `Vendor` (removes `VendorAccount` & `Simulator`): server-managed `payment_gateways` (`code` + `driver`, `.env` sandbox/prod credentials), gateway-owned `payment_channels` with UI metadata, admin read + `is_active` toggle API, `PaymentGatewayAdapterInterface`, and `E2PayAdapter` (Direct Server 1.4.0 + Hosted CC). |
| [x] | 3 | **`Tenant`** | `Auth`, `Gateway` | **Done** | [tenant-module.md](./spec/tenant-module.md) | Mutable `environment` (`sandbox`\|`production`) and `payment_gateway_id` validated against `.env` credentials & active gateway, environment-neutral `api_key` (`sig_*`) + encrypted `secret_key`, `webhook_url` & `redirect_url`, `tenant.signature` HMAC middleware, cross-module `TenantService`. |
| [x] | 4 | **`Payment`** | `Auth`, `Gateway`, `Tenant` | **Done** | [payment-module.md](./spec/payment-module.md) | Hosted-only S2S Payment create/show/cancel with idempotency & `environment`/`payment_gateway_id` snapshots, Hosted Checkout API (`GET` + channel select/switch with best-effort cancel, no `/simulate`), inbound `/api/v1/gateways/{code}/webhook` & `/redirect`, anomaly flags, auto-expiry, reconciliation/sync, admin demo payment. |
| [x] | 5 | **`Webhook`** | `Auth`, `Tenant`, `Payment` | **Done** | [webhook-module.md](./spec/webhook-module.md) | `PaymentStatusChanged` listener (`DB::afterCommit`), Redis queued **WebhookDelivery** to Tenant `webhook_url` with HMAC-SHA256 signing and 5-attempt exponential backoff on one record, admin delivery log & manual retry API. |

---

## 4. Module Done Criteria

A module moves to **`Done`** (`[x]`) only when every check passes:

- [ ] Implementation aligns with `docs/spec/<module>-module.md`, [GLOSSARY.md](./GLOSSARY.md), and active [ADRs](./adr/).
- [ ] Migrations, services, controllers, Form Requests, API Resources, and seeders follow [CODE_STYLE.md](./CODE_STYLE.md) with SQLite `:memory:` / MySQL parity.
- [ ] `php artisan test` passes across root `tests/` and all `Modules/*/tests/`.
- [ ] `vendor/bin/pint --test` passes on modified files (accounting only for Pint's `not_operator_with_successor_space` preset conflict if applicable).
- [ ] [API_CONTRACT.md](./API_CONTRACT.md) and [sig-pay.postman_collection.json](../sig-pay.postman_collection.json) reflect every endpoint.
- [ ] Module row in Section 3 is checked off (`[x]`, **Done**).

---

## 5. Phase 1 Scope vs. Out of Scope (Phase 2+)

### In Scope (Phase 1)
- Five backend modules (`Auth`, `Gateway`, `Tenant`, `Payment`, `Webhook`) supporting **E2Pay** (`sandbox` & `production`) via Direct Server 1.4.0 (non-CC) and Hosted Payment Page (`CREDIT_CARD`).
- Hosted Payment Page API surface only for internal apps (`fe-sig-pay-2` renders the UI).
- Server-managed **PaymentGateway** registry (`code` + `driver` in `.env`/config) with gateway-owned **PaymentChannel** list and admin `is_active` toggles.
- Mutable **Tenant** (`environment` + `payment_gateway_id`) with immutable **Payment** snapshots, S2S HMAC auth, idempotency, channel switching, outbound webhooks, auto-expiry, reconciliation, anomaly detection, and admin demo payment.

### Out of Scope for Phase 1 (Deferred to Phase 2+)
- Direct API payment creation for internal apps (skipping SIG Pay's Hosted Payment Page).
- Additional third-party gateway adapters (`Midtrans`, `Xendit`, direct BI-SNAP bank APIs) — architecture is ready via `PaymentGatewayAdapterInterface`.
- Per-**Tenant** subset channel allowlists (Phase 1 inherits all active channels of the bound **PaymentGateway**).
- Dynamic multi-gateway routing rules per **Tenant**.
- Automated post-payment refund workflows (`PAID → REFUNDED` gateway refund calls).
- Corporate SSO login activation (schema columns and `/auth/sso-status` only in Phase 1).
- MDR/fee calculation, surcharge rules, financial settlement ledger, or IP allowlisting.

---

## 6. Phase 1 Release Readiness Criteria

- [ ] **Server-Managed Gateways & Admin Governance:** `PaymentGateway` (`e2pay_default`) and its `PaymentChannel` rows seed from server config with `.env` credentials (zero secrets in DB/HTTP); `super_admin` can toggle `is_active` and manage **Tenant** records; `operator` and `viewer` RBAC permissions enforce least privilege.
- [ ] **Hosted Payment Page + E2Pay Sandbox End-to-End:** SIG Connect creates a **Payment** via signed S2S request with `X-Idempotency-Key` → customer opens Hosted Payment Page, sees E2Pay's active channels, picks a channel (and can switch channels via best-effort cancel) → E2Pay Direct Server (non-CC) or Hosted Page (`CREDIT_CARD`) processes payment → inbound `/api/v1/gateways/e2pay_default/webhook` verifies `skey`, ACKs E2Pay, marks `PAID`, dispatches signed outbound **WebhookDelivery** to SIG Connect `webhook_url` → customer lands on SIG Connect `redirect_url` (via polling for inline channels or `/api/v1/gateways/e2pay_default/redirect` `303` for redirect/CC channels).
- [ ] **Tenant Mutability Safety:** Switching a **Tenant**'s `environment` or `payment_gateway_id` validates `.env` credentials and never corrupts in-flight `PENDING` **Payment** records.
- [ ] **Failure, Expiry, Cancellation, & Anomaly Safety:** Stale `PENDING` payments expire automatically, Tenant cancel executes best-effort cancel, scheduled & manual reconciliation recover stuck attempts, late/duplicate callbacks flag `DUPLICATE_PAYMENT`/`LATE_PAYMENT` safely, and failed outbound webhooks retry 5x with manual admin retry.
- [ ] **Operational Readiness:** Persistent Redis Queue Worker and Laravel Scheduler run cleanly with `php artisan config:cache` enabled (zero `env()` calls outside `config/`).
