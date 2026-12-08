# Tenant Module Specification

> **Status:** Implemented  
> **Module:** `Tenant`  
> **Related Docs:** [PRD.md](../PRD.md) · [GLOSSARY.md](../GLOSSARY.md) · [ARCHITECTURE.md](../ARCHITECTURE.md) · [API_CONTRACT.md](../API_CONTRACT.md) · [ADR 0002](../adr/0002-vendor-agnostic-methods-and-routing-seam.md) · [ADR 0003](../adr/0003-api-error-contract-and-exception-handling.md)

## Problem Statement

Internal PT Saraswanti Indo Genetech applications (**Tenant**) need a controlled, self-contained way to onboard to SIG Pay, authenticate server-to-server (S2S) payment requests, route Sandbox and Production transactions to separate merchant accounts (**VendorAccount**), and receive environment-isolated outbound notifications (**WebhookDelivery**) and customer redirects. Without a dedicated `Tenant` module enforcing strict Sandbox vs. Production credential and URL isolation, immutable application identifiers, one-time secret disclosure, immediate key rotation, and fail-closed S2S HMAC signature verification, internal applications could accidentally route Sandbox tests into Production endpoints or servers, leak decrypted API secrets through admin read endpoints, or force downstream modules (`Payment` and `Webhook`) to duplicate credential lookup and cryptographic signing logic.

## Solution

Build the `Tenant` module as the single source of truth for internal **Tenant** registration, dual-environment credential management, per-environment **VendorAccount** and URL configuration, S2S HMAC-SHA256 request authentication (`tenant.signature`), and outbound webhook payload signing. Admins manage **Tenant** lifecycles without hard deletion, receive generated or rotated secrets strictly once, and can update metadata safely even during a **Vendor** kill-switch incident. Downstream modules (`Payment` and `Webhook`) consume concrete `TenantService` methods and the permanent `tenant.signature` middleware without ever reading or decrypting **Tenant** secrets directly.

## User Stories

### Tenant Listing & Inspection (Admin Portal)
1. As an admin with `tenants.view`, I want to list all registered **Tenant** records with pagination (`page`, `perPage`), keyword `search` across `name` and `appId`, `isActive` filtering, and sorting by `name`, `appId`, `createdAt`, or `isActive`, so that I can locate and audit internal applications quickly.
2. As an admin with `tenants.view`, I want each **Tenant** in the list and detail responses to include eager-loaded `sandboxVendorAccount` and `prodVendorAccount` summaries (without any vendor secret values), so that I can see which **VendorAccount** handles each environment at a glance.
3. As an admin with `tenants.view`, I want to inspect a single **Tenant** by its UUID, so that I can review its `appId`, public API keys (`sandboxApiKey`, `prodApiKey`), per-environment webhook and redirect URLs, active status, and assigned **VendorAccount** bindings.
4. As a security administrator, I want `GET` list and detail responses for **Tenant** records to never expose `sandboxSecretKey` or `prodSecretKey`, so that decrypted secrets cannot leak via admin browsing, browser history, or HTTP logs.

### Tenant Creation & Onboarding
5. As a `super_admin` with `tenants.manage`, I want to create a new **Tenant** with an explicit unique lowercase slug `appId` (for example `lims` or `erp-finance`) and display `name`, so that every internal application has a predictable, stable identifier across logs and audits.
6. As a `super_admin` with `tenants.manage`, I want SIG Pay to automatically generate both Sandbox (`pk_sbx_*` / `sk_sbx_*`) and Production (`pk_live_*` / `sk_live_*`) key pairs upon **Tenant** creation and return `sandboxSecretKey` and `prodSecretKey` strictly once in the `201 Created` response, so that I can hand credentials to the application team securely without storing plaintext secrets in readable endpoints.
7. As a `super_admin` with `tenants.manage`, I want `sandboxVendorAccountId` and `prodVendorAccountId` to be optional (`nullable`) when creating a **Tenant**, so that an internal application can onboard to Sandbox before its Production **VendorAccount** is provisioned.
8. As a `super_admin` with `tenants.manage`, I want any non-null `sandboxVendorAccountId` or `prodVendorAccountId` supplied during creation to be validated against `VendorService::findActiveAccount()` for its matching environment (`sandbox` or `production`), so that inactive, missing, parent-disabled, or wrong-environment **VendorAccount** assignments are rejected upfront.
9. As a `super_admin` with `tenants.manage`, I want `sandboxWebhookUrl`, `prodWebhookUrl`, `sandboxDefaultRedirectUrl`, and `prodDefaultRedirectUrl` to be optional (`nullable`) and strictly isolated by environment, so that Sandbox testing never sends webhooks or customer redirects to Production application servers.
10. As a `super_admin` with `tenants.manage`, I want every non-null webhook or redirect URL to be validated as a well-formed `http` or `https` URL, so that malformed or unsafe URI schemes (such as `javascript:` or `file:`) are rejected at the API boundary.

### Tenant Updates, Status Toggle, & Key Rotation
11. As a `super_admin` with `tenants.manage`, I want `PUT /api/v1/admin/tenants/{id}` to support partial updates (only mutating keys sent in the request, while allowing explicit `null` to clear nullable **VendorAccount** bindings or URLs), so that I can update one configuration field without resending every field.
12. As a `super_admin` with `tenants.manage`, I want `appId` to remain immutable after **Tenant** creation, so that downstream references, logs, and audit trails are never broken by accidental renaming.
13. As a `super_admin` with `tenants.manage`, I want `PUT /api/v1/admin/tenants/{id}` to validate `sandboxVendorAccountId` or `prodVendorAccountId` via `VendorService::findActiveAccount()` only when the value is changed to a new non-null ID, so that I can still update a **Tenant**'s `name` or URLs during an emergency **Vendor** or **VendorAccount** kill-switch.
14. As a `super_admin` with `tenants.manage`, I want **Tenant** activation status to be controlled exclusively through `PUT /api/v1/admin/tenants/{id}/status` with `{ "isActive": boolean }` and without any `DELETE` endpoint, so that suspended applications immediately lose S2S access while historical **Payment** and **WebhookDelivery** records remain intact.
15. As a `super_admin` with `tenants.manage`, I want to rotate a **Tenant**'s Sandbox or Production key pair independently via `POST /api/v1/admin/tenants/{id}/rotate-keys` with `{ "environment": "sandbox" | "production" }`, so that compromising or rotating one environment never disrupts the other environment.
16. As a `super_admin` with `tenants.manage`, I want key rotation to immediately replace both the `api_key` and `secret_key` for the selected environment atomically (immediate revocation, no grace period) and return `{ id, appId, environment, apiKey, secretKey, rotatedAt }` strictly once without exposing the other environment's secret, so that leaked keys are invalidated instantaneously.
17. As an `operator` or `viewer` without `tenants.manage`, I want read access to `GET` **Tenant** endpoints while receiving `403 Forbidden` on create, update, status toggle, and key rotation requests, so that RBAC boundaries are strictly enforced.

### S2S HMAC Request Authentication (`tenant.signature`)
18. As an internal **Tenant** backend calling S2S APIs, I want my request authenticated using `X-Api-Key`, `X-Timestamp`, and `X-Signature` headers signed with HMAC-SHA256 over `"{METHOD}\n{PATH}\n{TIMESTAMP}\n{SHA256(rawBody)}"` (with uppercase method and leading-slash path excluding domain and query string), so that requests are tamper-evident and protected against replay attacks.
19. As a security administrator, I want S2S requests missing any required auth header, carrying a non-integer `X-Timestamp`, or drifting more than `±300` seconds from server time to fail immediately with structured `401` errors (`MISSING_AUTH_HEADERS`, `INVALID_TIMESTAMP`, `TIMESTAMP_EXPIRED`), so that malformed or replayed requests are stopped before database lookup.
20. As a security administrator, I want the `X-Api-Key` prefix (`pk_sbx_*` vs. `pk_live_*`) to automatically select the Sandbox or Production environment and reject unrecognized prefixes before querying the database, so that Sandbox keys can never access Production flows and invalid prefixes do not hit MySQL.
21. As a security administrator, I want unknown API keys and invalid HMAC signatures (verified via constant-time comparison) to return a uniform `401` (`INVALID_TENANT_CREDENTIALS`) before checking whether the **Tenant** is active, so that unauthenticated callers cannot enumerate valid keys or tenant suspension states.
22. As an internal **Tenant** developer whose valid signed request hits a suspended account, I want the middleware to return `403` (`TENANT_INACTIVE`) only after cryptographic signature verification succeeds, so that authorized internal engineers receive clear operational feedback without exposing enumeration vectors.
23. As a downstream `Payment` controller protected by `tenant.signature`, I want the middleware to attach the authenticated **Tenant** model (`tenant`) and resolved environment enum (`tenant_environment`) onto request attributes, so that payment endpoints never repeat credential lookup or environment parsing.

### Cross-Module Consumption (`Payment` & `Webhook`) & Bootstrapping
24. As the `Payment` module (`VendorRoutingService`), I want a single `TenantService` method that resolves a **Tenant**'s default **VendorAccount** for a given environment—throwing a structured domain error (`422 TENANT_VENDOR_ACCOUNT_NOT_CONFIGURED`) if unset and validating active status through `VendorService::findActiveAccount()`—so that routing stays clean and fails consistently.
25. As the `Webhook` module, I want a single `TenantService` method that signs an outbound webhook payload (`"{timestamp}.{rawJsonBody}"`) using the **Tenant**'s encrypted secret key for the payment's environment (`sandbox` or `production`), so that decrypted **Tenant** secrets never cross module boundaries and Sandbox/Production webhook signatures remain isolated.
26. As a developer or QA engineer bootstrapping a local, testing, or staging environment, I want an idempotent `Tenant` database seeder that creates one demo Sandbox **Tenant** wired to the default `SIG Pay Simulator Default` **VendorAccount** without overwriting existing credentials or seeding dummy data in production, so that end-to-end testing works out of the box safely.

## Implementation Decisions

### Module Scope & Permanent Boundary
- All **Tenant** persistence, admin management APIs, API key generation/rotation, S2S HMAC request verification, `VerifyTenantSignature` middleware (registered under the `tenant.signature` alias), and outbound webhook signing live permanently inside the `Tenant` module.
- Dependency direction remains strictly one-way (`Tenant → Vendor`; downstream `Payment → Tenant` and `Webhook → Tenant`). Because `VerifyTenantSignature` depends exclusively on `Tenant` and `VendorEnvironment` (zero dependency on `Payment`), it stays permanently owned by `Tenant` and does not need to move to `Payment` later.
- All Admin API endpoints follow strict `camelCase` JSON inputs and outputs, dedicated Form Requests (including `index`), thin Controllers using the `$dto` array pattern, concrete `TenantService` injection, mandatory API Resources, and ADR 0003 error handling via `BusinessException` and `ApiExceptionHandler`.

### Database Schema (`tenants` Table, UUID PK, SQLite/MySQL Parity)
- `id`: UUID primary key (`HasUuids`).
- `name`: string (`max:150`).
- `app_id`: string (`max:64`), unique, lowercase slug (`^[a-z0-9]+(?:-[a-z0-9]+)*$`), immutable after creation.
- `sandbox_api_key`: string (`max:64`), unique (`pk_sbx_` + 32 random alphanumeric characters).
- `sandbox_secret_key`: text, Laravel `encrypted` cast (`sk_sbx_` + 48 random alphanumeric characters), hidden from serialization.
- `prod_api_key`: string (`max:64`), unique (`pk_live_` + 32 random alphanumeric characters).
- `prod_secret_key`: text, Laravel `encrypted` cast (`sk_live_` + 48 random alphanumeric characters), hidden from serialization.
- `sandbox_vendor_account_id`: nullable UUID FK → `vendor_accounts.id` (`restrictOnDelete()`).
- `prod_vendor_account_id`: nullable UUID FK → `vendor_accounts.id` (`restrictOnDelete()`).
- `sandbox_webhook_url`: nullable string (`max:2048`).
- `prod_webhook_url`: nullable string (`max:2048`).
- `sandbox_default_redirect_url`: nullable string (`max:2048`).
- `prod_default_redirect_url`: nullable string (`max:2048`).
- `is_active`: boolean, default `true`, indexed.
- `timestamps` (`created_at`, `updated_at`).

### Admin API Contract (`/api/v1/admin/tenants`, `auth:sanctum`)
- `GET /api/v1/admin/tenants` (`can:tenants.view`): Paginated list supporting `page`, `perPage`, `search` (matches `name` or `app_id`), `isActive`, `sortField` (`name`, `appId`, `createdAt`, `isActive`), and `sortDirection` (`asc`, `desc`). Eager-loads `sandboxVendorAccount.vendor` and `prodVendorAccount.vendor`. Never returns secrets.
- `POST /api/v1/admin/tenants` (`can:tenants.manage`): Creates a **Tenant** with required `name` and `appId`, plus optional (`nullable`) `sandboxVendorAccountId`, `prodVendorAccountId`, `sandboxWebhookUrl`, `prodWebhookUrl`, `sandboxDefaultRedirectUrl`, `prodDefaultRedirectUrl`, and optional `isActive` (default `true`). Generates both Sandbox and Production key pairs, validates any non-null vendor account via `VendorService::findActiveAccount()`, and returns `201 Created` including `sandboxSecretKey` and `prodSecretKey` strictly once.
- `GET /api/v1/admin/tenants/{id}` (`can:tenants.view`): Returns single **Tenant** detail with eager-loaded vendor accounts and zero secrets.
- `PUT /api/v1/admin/tenants/{id}` (`can:tenants.manage`): Partial update (`sometimes`) for `name`, `sandboxVendorAccountId`, `prodVendorAccountId`, `sandboxWebhookUrl`, `prodWebhookUrl`, `sandboxDefaultRedirectUrl`, and `prodDefaultRedirectUrl`. Explicit `null` clears nullable fields; `appId` is immutable (not accepted/updated); `isActive` is excluded (managed exclusively via `PUT /{id}/status`). Calls `VendorService::findActiveAccount()` only when a vendor account ID is changed to a new non-null UUID different from the currently stored ID so vendor kill-switches never block unrelated **Tenant** edits.
- `PUT /api/v1/admin/tenants/{id}/status` (`can:tenants.manage`): Accepts `{ "isActive": boolean }` and updates `is_active`.
- `POST /api/v1/admin/tenants/{id}/rotate-keys` (`can:tenants.manage`): Accepts `{ "environment": "sandbox" | "production" }`, atomically replaces that environment's `api_key` and `secret_key` (immediate revocation), and returns `200 OK` with `{ id, appId, environment, apiKey, secretKey, rotatedAt }` once without exposing the other environment's secret.
- No `DELETE` endpoint exists for **Tenant**.

### URL & Key Hygiene Rules
- All four URL fields validate as well-formed URLs restricted strictly to `http` and `https` schemes (`url:http,https`).
- Generated keys use cryptographically secure random strings formatted as `pk_sbx_<32>`, `sk_sbx_<48>`, `pk_live_<32>`, and `sk_live_<48>`.
- Both `sandbox_secret_key` and `prod_secret_key` are stored via Eloquent `encrypted` casts, excluded via `$hidden`, and never logged or returned outside the one-time create and rotate-keys responses.

### S2S HMAC Authentication (`tenant.signature`)
- Registered globally as middleware alias `tenant.signature`.
- Enforces the exact verification pipeline using `BusinessException` (rendered through `ApiExceptionHandler` per ADR 0003):
  1. Require non-empty `X-Api-Key`, `X-Timestamp`, and `X-Signature` headers → otherwise throw `401 MISSING_AUTH_HEADERS`.
  2. Require `X-Timestamp` to be a valid integer Unix epoch in seconds (`ctype_digit`) → otherwise throw `401 INVALID_TIMESTAMP`.
  3. Require `abs(now()->timestamp - (int) $timestamp) <= 300` → otherwise throw `401 TIMESTAMP_EXPIRED`.
  4. Inspect `X-Api-Key` prefix (`pk_sbx_` → `VendorEnvironment::SANDBOX` / `sandbox_api_key` / `sandbox_secret_key`; `pk_live_` → `VendorEnvironment::PRODUCTION` / `prod_api_key` / `prod_secret_key`); reject any other prefix without querying the database → `401 INVALID_TENANT_CREDENTIALS`.
  5. Look up the **Tenant** by the matching API key column; if absent, throw `401 INVALID_TENANT_CREDENTIALS`.
  6. Compute canonical string `"{METHOD}\n{PATH}\n{TIMESTAMP}\n{SHA256(rawBody)}"` where `{METHOD}` is uppercase HTTP verb, `{PATH}` always starts with `/` and excludes domain and query string, and `{SHA256(rawBody)}` is lowercase hex SHA-256 of the raw request body (using `SHA256("")` for empty bodies). Compare lowercase hex HMAC-SHA256 using `hash_equals`; on mismatch throw `401 INVALID_TENANT_CREDENTIALS`.
  7. After signature verification succeeds, check `$tenant->is_active`; if `false`, throw `403 TENANT_INACTIVE`.
  8. Attach authenticated `Tenant` (`tenant`) and `VendorEnvironment` (`tenant_environment`) to `$request->attributes` for downstream controllers.

### Cross-Module `TenantService` Seams
Injected directly as a concrete service by `Payment` and `Webhook`:
- `verifyS2SRequest(string $method, string $path, string $rawBody, ?string $apiKey, ?string $timestamp, ?string $signature): array` (returning `['tenant' => Tenant, 'environment' => VendorEnvironment]`) — encapsulates the full S2S HMAC verification logic without accepting HTTP `Request` objects inside the service.
- `resolveDefaultVendorAccount(Tenant $tenant, VendorEnvironment $environment): VendorAccount` — reads `sandbox_vendor_account_id` or `prod_vendor_account_id`, throws `BusinessException` (`422`, `TENANT_VENDOR_ACCOUNT_NOT_CONFIGURED`) if `null`, and validates active status via `VendorService::findActiveAccount()`.
- `signOutboundWebhook(Tenant $tenant, VendorEnvironment $environment, int $timestamp, string $rawJsonBody): string` — computes `hash_hmac('sha256', "{$timestamp}.{$rawJsonBody}", $secretKey)` using the environment-matching decrypted secret key so `Webhook` never accesses raw secret attributes directly.
- `resolveWebhookUrl(Tenant $tenant, VendorEnvironment $environment): ?string` and `resolveDefaultRedirectUrl(Tenant $tenant, VendorEnvironment $environment): ?string` — convenience environment-aware readers for `Webhook` and `Payment`.

### Idempotent Database Seeder
- `TenantDatabaseSeeder` executes only when `app()->environment(['local', 'testing', 'staging'])` (strict no-op in `production`).
- Idempotently creates one Sandbox demo **Tenant** (`app_id: sig-demo`, linked to the seeded `SIG Pay Simulator Default` Sandbox **VendorAccount** when present) via `firstOrCreate` keyed on `app_id`, never rotating or overwriting existing keys on repeated runs.

## Testing Decisions

- **What Makes a Good Test**: Verify observable external behavior—HTTP status codes, `camelCase` JSON envelopes, ADR 0003 `errorCode` values, one-time secret exposure vs. secret-free `GET` responses, encrypted database persistence, immediate key revocation, RBAC enforcement, S2S HMAC verification/anti-replay, and real cross-module validation against `VendorService`—on real SQLite `:memory:` (`RefreshDatabase`). Avoid mocking Eloquent models or internal `TenantService` methods.
- **Testing Seams**:
  1. **Admin HTTP API Seam (`/api/v1/admin/tenants*`)**: Feature tests authenticating real `super_admin`, `operator`, `viewer`, and inactive Sanctum users covering:
     - Listing with pagination, `search` (`name`, `appId`), `isActive` filter, sorting, and eager-loaded `sandboxVendorAccount`/`prodVendorAccount` (zero vendor or tenant secrets exposed).
     - Creating a **Tenant** with explicit slug `appId`, duplicate `appId` rejection, nullable vs. populated vendor accounts (real `VendorService::findActiveAccount()` checks for missing, inactive, parent-inactive, and wrong-environment accounts), `http`/`https` URL validation (rejecting `javascript:`/`file:` schemes), one-time `sandboxSecretKey`/`prodSecretKey` disclosure, and encrypted storage in DB.
     - Partial `PUT` updates (updating single fields, explicitly clearing nullable fields with `null`, preserving `appId` immutability, ignoring/excluding `isActive`, and verifying metadata/URL edits still succeed even after a bound `VendorAccount` or parent `Vendor` is deactivated via kill-switch).
     - Status toggle via `PUT /{id}/status`, RBAC `403` enforcement for `operator`/`viewer`, and verifying no `DELETE` route exists (`405`).
     - Key rotation via `POST /{id}/rotate-keys` for `sandbox` and `production` independently, confirming one-time secret response, isolation of the other environment's keys, and immediate invalidation of the previous key pair.
  2. **S2S Middleware HTTP Seam (`tenant.signature` Probe Route)**: Feature tests registering a lightweight test-only probe route protected by `tenant.signature` verifying:
     - Valid signed `GET` (with query string ignored in canonical path and empty-body SHA-256) and `POST` (with JSON body) requests in both `sandbox` (`pk_sbx_*`) and `production` (`pk_live_*`) modes attach the expected `Tenant` and `VendorEnvironment` attributes.
     - Missing headers (`401 MISSING_AUTH_HEADERS`), non-numeric timestamps (`401 INVALID_TIMESTAMP`), expired/future timestamps beyond ±300s (`401 TIMESTAMP_EXPIRED`), invalid prefixes, unknown API keys, mismatched signatures, and rotated-away old keys (`401 INVALID_TENANT_CREDENTIALS`).
     - Inactive **Tenant** returns `401 INVALID_TENANT_CREDENTIALS` when signature is wrong (anti-enumeration) and `403 TENANT_INACTIVE` only when signature is valid.
  3. **Cross-Module `TenantService` & Seeder Seam**:
     - Integration tests against real `TenantService` + `VendorService` confirming `resolveDefaultVendorAccount()` succeeds for active accounts, throws `422 TENANT_VENDOR_ACCOUNT_NOT_CONFIGURED` when unset, and propagates `VendorService` errors when the bound account or parent vendor is inactive.
     - Verification that `signOutboundWebhook()` signs with `sandbox_secret_key` vs. `prod_secret_key` according to `VendorEnvironment`, and `resolveWebhookUrl()` / `resolveDefaultRedirectUrl()` return the environment-matching URLs.
     - Consecutive runs of `TenantDatabaseSeeder` verifying idempotency without overwriting generated keys, and verifying no demo tenant is seeded when environment is `production`.
- **Prior Art**: Follows the established testing conventions in `Modules/Auth` and `Modules/Vendor` (`RefreshDatabase`, SQLite `:memory:`, Sanctum authentication, `BusinessException` `errorCode` assertions, and idempotent seeder tests).

## Out of Scope

- Dual-key grace periods or overlapping key rotation windows (single active key pair per environment with immediate revocation).
- Per-**Tenant** IP allowlisting or mTLS client certificates.
- Per-**Tenant** dynamic vendor routing rule tables (handled by Phase 2 evolution inside `VendorRoutingService` per ADR 0002).
- Outbound SSRF private-IP blocking / DNS rebinding enforcement during HTTP delivery (owned by the outbound HTTP delivery layer in the `Webhook` module when sending webhooks).
- `Payment` S2S endpoints, Hosted Checkout, and `Webhook` delivery jobs/controllers (covered in their own subsequent module specs).

## Further Notes

- Synchronize [ARCHITECTURE.md](../ARCHITECTURE.md), [API_CONTRACT.md](../API_CONTRACT.md), and [CODE_STYLE.md](../CODE_STYLE.md) to reflect the environment-isolated URL fields (`sandbox_webhook_url`, `prod_webhook_url`, `sandbox_default_redirect_url`, `prod_default_redirect_url`) before implementation begins.
- Upon completing implementation and verification of this module, update [sig-pay.postman_collection.json](../../sig-pay.postman_collection.json) with all `Tenant` Admin endpoints and mark **`Tenant`** as **`Done`** (`[x]`) in [PRD.md](../PRD.md).
