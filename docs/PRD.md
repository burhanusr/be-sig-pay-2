# Product Requirements Document (PRD) — SIG Pay (`be-sig-pay-2`)

> **Status:** Active (Phase 1 In Progress — 5 of 5 Modules Completed)  
> **Document Role:** Single source of truth for product scope, module delivery progress, and Phase 1 release readiness.  
> **Technical References:** [GLOSSARY.md](./GLOSSARY.md) · [ARCHITECTURE.md](./ARCHITECTURE.md) · [API_CONTRACT.md](./API_CONTRACT.md) · [CODE_STYLE.md](./CODE_STYLE.md) · [ADRs](./adr/)

---

## 1. Product Vision & Objectives

SIG Pay (`be-sig-pay-2`) is the centralized internal payment gateway hub for **PT Saraswanti Indo Genetech**. It decouples internal SIG applications (**Tenant**) from external payment gateways (**Vendor**) so every internal product integrates once—using one S2S API, one Hosted Checkout flow, and one outbound webhook contract—while SIG operations can monitor server-managed **VendorAccount** records, toggle channels, switch gateways, and monitor payments from a single Admin Portal.

### Core Objectives (Phase 1)
1. **Single Internal Integration Surface:** Internal **Tenant** backends integrate via authenticated S2S HMAC APIs and receive signed outbound **WebhookDelivery** notifications without knowing vendor-specific protocols.
2. **Strict Sandbox vs. Production Isolation:** Every **Tenant** operates isolated API credentials, default **VendorAccount** bindings, webhook endpoints, and redirect URLs for `sandbox` and `production`.
3. **Flexible Payment Experience:** Support both **Hosted Checkout** (customers can freely switch **PaymentChannel** via best-effort cancel without changing the **Tenant**'s `referenceId`) and **Direct API** flows.
4. **Zero Raw Cardholder Data Scope:** `CREDIT_CARD` transactions flow strictly through vendor-hosted pages (`REDIRECT_URL` / `FORM_POST`); SIG Pay never receives, logs, or stores PAN/CVV.
5. **Operational Resilience:** Global/per-channel kill-switches, automated expiration and vendor status reconciliation, duplicate payment anomaly detection, and manual admin sync/webhook retry.

---

## 2. Actors & Consumers

| Actor | Role in SIG Pay | Primary Surface |
|---|---|---|
| **Internal Application Backend (`Tenant`)** | Creates, queries, and cancels **Payment** records; receives signed outbound **WebhookDelivery** events. | S2S API (`/api/v1/payments/*`, protected by `tenant.signature`) |
| **End Customer** | Views payment details, chooses or switches **PaymentChannel**, and completes payment on Hosted Checkout or vendor-hosted 3DS pages. | Public Hosted Checkout API (`/api/v1/checkout/*`) |
| **External Payment Gateway (`Vendor`)** | Executes charges (`simulator`, `e2pay_fiuu`) and delivers inbound **VendorCallback** notifications and browser returns. | Inbound Callback API (`/api/v1/callbacks/vendors/*`) |
| **Admin Portal Staff (`super_admin`, `operator`, `viewer`)** | Manages **Vendor** / catalog / **Tenant** records, inspects server-managed **VendorAccount** status, monitors payments and callbacks, runs demo payments/reconciliation, and retries webhooks per RBAC permissions. | Admin Portal API (`/api/v1/auth/*`, `/api/v1/admin/*`) |

---

## 3. Module Delivery Tracker

Modules follow a strictly unidirectional dependency order: `Auth` → `Vendor` → `Tenant` → `Payment` → `Webhook`.  
**Update rule:** Mark a module `[x]` (`Done`) only when all items in Section 4 (*Module Done Criteria*) are satisfied.

| Done | Order | Module | Depends On | Status | Specification | Core Deliverables |
|---|---|---|---|---|---|---|
| [x] | 1 | **`Auth`** | — | **Done** | [auth-module.md](./spec/auth-module.md) | Admin Sanctum login, single-use SVG CAPTCHA, login lockout, native Gate RBAC (`super_admin`, `operator`, `viewer`), SSO readiness columns/endpoint. |
| [x] | 2 | **`Vendor`** | `Auth` | **Done** | [vendor-module.md](./spec/vendor-module.md) | Master **Vendor** kill-switch registry, server-managed multi-account **VendorAccount** (read-only Admin API, `.env` credentials by `code`), 2-tier **PaymentMethod**/**PaymentChannel** catalog, **VendorChannel** mappings, `VendorAdapterInterface`, `SimulatorAdapter`, `E2PayFiuuAdapter` (Fiuu Direct Server 1.4.0 & Hosted CC). |
| [x] | 3 | **`Tenant`** | `Auth`, `Vendor` | **Done** | [tenant-module.md](./spec/tenant-module.md) | **Tenant** admin CRUD, dual-environment key generation & immediate rotation, per-environment **VendorAccount** binding & webhook/redirect URLs, permanent `tenant.signature` S2S HMAC middleware, cross-module `TenantService` seams. |
| [x] | 4 | **`Payment`** | `Auth`, `Vendor`, `Tenant` | **Done** | [payment-module.md](./spec/payment-module.md) | S2S Payment create/show/cancel with idempotency conflict protection, Hosted Checkout & channel switching (best-effort cancel), `VendorRoutingService` (Phase 1 default binding), inbound **VendorCallback** & return URL handling, `DUPLICATE_PAYMENT`/`LATE_PAYMENT` anomaly detection, scheduled expiration & reconciliation, admin inspection/demo/sync APIs. |
| [x] | 5 | **`Webhook`** | `Auth`, `Tenant`, `Payment` | **Done** | [webhook-module.md](./spec/webhook-module.md) | `PaymentStatusChanged` listener (`DB::afterCommit`), Redis queued **WebhookDelivery** with HMAC-SHA256 signing and 5-attempt exponential backoff on one record, admin delivery log & manual retry API. |

---

## 4. Module Done Criteria

A module moves to **`Done`** (`[x]`) in the tracker above only when every check passes:

- [ ] Module specification finalized under `docs/spec/<module>-module.md` and aligned with [GLOSSARY.md](./GLOSSARY.md) and active [ADRs](./adr/).
- [ ] Migrations, services, controllers, Form Requests, API Resources, and seeders implemented per [CODE_STYLE.md](./CODE_STYLE.md) with SQLite `:memory:` / MySQL parity.
- [ ] Automated test suite (`php artisan test`) passes across root `tests/` and all `Modules/*/tests/` without regressions.
- [ ] Formatting check (`vendor/bin/pint --test`) passes on modified files (accounting for the documented `not_operator_with_successor_space` preset exception if applicable).
- [ ] [API_CONTRACT.md](./API_CONTRACT.md) and [sig-pay.postman_collection.json](../sig-pay.postman_collection.json) reflect every added or updated endpoint.
- [ ] Module row in Section 3 of this PRD is checked off (`[x]`, **Done**).

---

## 5. Phase 1 Scope vs. Non-Goals (Phase 2+)

### In Scope (Phase 1)
- Five backend modules (`Auth`, `Vendor`, `Tenant`, `Payment`, `Webhook`) covering Sandbox (`simulator`, `e2pay_fiuu`) and Production (`e2pay_fiuu`).
- Unified `camelCase` API envelopes and `ApiExceptionHandler` error contract ([ADR 0003](./adr/0003-api-error-contract-and-exception-handling.md)).
- Separation of **Payment** and **PaymentAttempt** for unrestricted channel switching on Hosted Checkout ([ADR 0001](./adr/0001-separate-payment-and-payment-attempt.md)).
- Centralized `VendorRoutingService` seam using each **Tenant**'s default per-environment **VendorAccount** ([ADR 0002](./adr/0002-vendor-agnostic-methods-and-routing-seam.md)).

### Out of Scope for Phase 1 (Deferred to Phase 2+)
- Dynamic routing rule engine (routing by `customerTier`, amount tier, or channel priority rules inside `VendorRoutingService`).
- Additional external **Vendor** adapters (`Midtrans`, `Xendit`, direct BI-SNAP bank APIs).
- Automated refund workflows (`PAID → REFUNDED` API and vendor refund adapter calls).
- Corporate SSO authentication flow activation (only schema columns and status endpoint exist in Phase 1).
- Transaction fee / MDR calculation, surcharge rules, financial settlement ledger, and per-`VendorAccount` channel override matrices.
- Dual-key grace period rotation or per-**Tenant** IP allowlisting.

---

## 6. Phase 1 Release Readiness Criteria

`be-sig-pay-2` Phase 1 is complete when all five modules are marked **`Done`** in Section 3 and the following end-to-end flows are verified:

- [ ] **Admin Bootstrap & Governance:** Server seeds active **VendorAccount** records backed by `.env` credentials (read-only in Admin Portal, zero secrets in HTTP/DB per ADR 0005), `super_admin` configures a **Tenant** (keys returned once only; `GET` responses expose zero secrets), while `operator` and `viewer` RBAC restrictions hold across all 5 modules.
- [ ] **Hosted Checkout + Channel Switch Flow:** **Tenant** creates a **Payment** via signed S2S request with `X-Idempotency-Key` → customer opens Hosted Checkout, selects a channel, switches to another channel (old attempt `CANCELLED` or `SUPERSEDED`), completes payment → inbound **VendorCallback** marks **Payment** `PAID` → **Tenant** receives signed `payment.paid` **WebhookDelivery**.
- [ ] **Direct API Flow:** **Tenant** creates a **Payment** with `paymentChannel` → receives immediate vendor-agnostic `activeAttempt.instruction` (and hosted `FORM_POST` / `REDIRECT_URL` for `CREDIT_CARD` with zero PAN/CVV).
- [ ] **Failure, Expiry, Cancellation, & Anomaly Safety:** Stale `PENDING` payments expire via scheduler, `Tenant` cancel performs best-effort vendor cancel, scheduled reconciliation updates stuck attempts, late duplicate payment callbacks set `anomaly_flag = DUPLICATE_PAYMENT` without corrupting status, and failed webhooks retry 5x with manual admin retry available.
- [ ] **Operational Readiness:** Persistent Redis Queue Worker and Laravel Scheduler run cleanly with `php artisan config:cache` enabled (zero `env()` calls outside `config/`).
