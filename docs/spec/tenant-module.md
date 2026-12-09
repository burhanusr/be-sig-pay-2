# Tenant Module Specification

**Status:** ready-for-agent

## Problem Statement

Internal applications like SIG Connect need to be registered once in SIG Pay, connected to a **PaymentGateway** (such as E2Pay), and switched smoothly between `sandbox` and `production` environments as testing finishes and production goes live. The previous `Tenant` model locked `environment` as immutable and bound API key prefixes (`pk_sbx_*` / `pk_live_*`) to a fixed environment and a legacy `VendorAccount`, forcing admins to create duplicate tenant records and change credentials in internal apps when switching environments.

## Solution

Redesign the `Tenant` module so each **Tenant** record represents one internal application (unique immutable `app_id`) linked to one active **PaymentGateway** with a mutable **Environment** (`sandbox` or `production`), a single environment-neutral S2S key pair (`sig_*` `api_key` and encrypted `secret_key`), and optional `webhook_url` and `redirect_url` defaults. Validate gateway availability and `.env` credential readiness whenever a tenant is created or updated, and authenticate S2S requests via HMAC-SHA256 middleware.

## User Stories

1. As a `super_admin`, I want to create a **Tenant** by providing its `name`, unique `appId`, `environment` (`sandbox` or `production`), `paymentGatewayId`, and optional `webhookUrl` / `redirectUrl`, so that an internal application like SIG Connect can connect to SIG Pay.
2. As a `super_admin`, I want SIG Pay to reject creating or updating a **Tenant** with `422` when the chosen **PaymentGateway** is inactive or lacks configured `.env` credentials for the chosen **Environment**, so that broken tenant bindings are prevented upfront.
3. As a `super_admin`, I want newly generated `apiKey` (`sig_*`) and plaintext `secretKey` to be returned strictly once upon **Tenant** creation, so that I can configure the internal application securely while keeping `secret_key` encrypted at rest.
4. As a `super_admin`, I want to update a **Tenant**'s `name`, `environment` (`sandbox` ↔ `production`), `paymentGatewayId`, `webhookUrl`, and `redirectUrl` on the same record while keeping `appId` immutable, so that I can move SIG Connect from E2Pay Sandbox to E2Pay Production (or switch gateways) without recreating the tenant or changing its S2S keys.
5. As a `super_admin`, I want to activate or deactivate a **Tenant** via `PUT /api/v1/admin/tenants/{id}/status`, so that I can suspend an internal application without deleting its transaction history.
6. As a `super_admin`, I want to atomically rotate a **Tenant**'s `apiKey` and `secretKey` via `POST /api/v1/admin/tenants/{id}/rotate-keys` and receive the new `secretKey` strictly once, so that compromised credentials can be revoked immediately.
7. As an admin user with `tenants.view`, I want to list and filter **Tenant** records by `environment`, `paymentGatewayId`, `isActive`, and `search`, and view detail with eager-loaded `paymentGateway`, without ever seeing `secretKey`.
8. As an `operator` or `viewer`, I want write actions on `/api/v1/admin/tenants` to be denied with `403 Forbidden`, so that only `super_admin` can manage internal application integrations.
9. As an internal application backend (SIG Connect), I want SIG Pay's S2S middleware to authenticate my requests using `X-Api-Key` (`sig_*`), `X-Timestamp` (±300s anti-replay window), and HMAC-SHA256 `X-Signature` over `{METHOD}\n{PATH}\n{TIMESTAMP}\n{SHA256(rawBody)}`, so that forged or replayed payment requests are rejected with `401`.
10. As an internal application backend whose **Tenant** has been deactivated, I want signed S2S requests to fail with `403 TENANT_INACTIVE` only after signature validation succeeds, so that tenant status is not leaked to unauthenticated callers.
11. As a `Webhook` service, I want `TenantService` to sign outbound webhook payloads using the **Tenant**'s decrypted `secret_key` and resolve its `webhook_url`, so that secret handling stays encapsulated inside the `Tenant` module.

## Implementation Decisions

- **Database schema (`tenants`):** `id` (UUID PK), `name` (string), `app_id` (unique string, immutable), `environment` (string cast to `Environment` backed Enum, indexed, mutable), `payment_gateway_id` (non-null UUID FK → `payment_gateways.id`, `restrictOnDelete()`, mutable), `api_key` (unique string, `sig_*` format), `secret_key` (encrypted text cast, hidden from serialization), `webhook_url` (nullable string), `redirect_url` (nullable string), `is_active` (boolean, indexed), timestamps.
- **Validation & Gateway readiness:**
  - On `create` and on `update` whenever `environment` or `paymentGatewayId` changes, call `GatewayService::assertGatewayReadyForEnvironment()` to ensure the **PaymentGateway** is active (`422 GATEWAY_INACTIVE`) and has complete `.env` credentials for the target **Environment** (`422 GATEWAY_ENVIRONMENT_NOT_CONFIGURED`).
  - Updating unrelated fields (e.g. `name`, `webhookUrl`, `redirectUrl`) when `environment` and `paymentGatewayId` are unchanged does not fail if the bound gateway was temporarily toggled inactive.
- **Admin API surface (`/api/v1/admin/tenants`, `auth:sanctum`):**
  - `GET /api/v1/admin/tenants` (`tenants.view`) — filters: `environment`, `paymentGatewayId`, `isActive`, `search`; sort allow-list: `name`, `appId`, `environment`, `createdAt`, `updatedAt`, `isActive`.
  - `POST /api/v1/admin/tenants` (`tenants.manage`) — returns one-time `TenantCreatedResource` including `apiKey` and `secretKey`.
  - `GET /api/v1/admin/tenants/{id}` (`tenants.view`) — detail with eager-loaded `paymentGateway`, no `secretKey`.
  - `PUT /api/v1/admin/tenants/{id}` (`tenants.manage`) — partial update of `name`, `environment`, `paymentGatewayId`, `webhookUrl`, `redirectUrl` (explicit `null` clears nullable URLs; `appId` immutable; `isActive` managed only on `/{id}/status`).
  - `PUT /api/v1/admin/tenants/{id}/status` (`tenants.manage`) — `{ "isActive": boolean }`.
  - `POST /api/v1/admin/tenants/{id}/rotate-keys` (`tenants.manage`) — atomic rotation returning one-time `TenantKeysRotatedResource`.
- **S2S HMAC middleware (`tenant.signature`):**
  - Checks required headers (`X-Api-Key`, `X-Timestamp`, `X-Signature`) → `401 MISSING_AUTH_HEADERS`.
  - Validates numeric timestamp (`401 INVALID_TIMESTAMP`) and ±300s skew (`401 TIMESTAMP_EXPIRED`).
  - Validates `sig_` key prefix before DB lookup; resolves tenant by `api_key`, compares HMAC-SHA256 using `hash_equals` → `401 INVALID_TENANT_CREDENTIALS`.
  - Checks `$tenant->is_active` after valid signature → `403 TENANT_INACTIVE`.
  - Attaches `$tenant` to request attributes (`$request->attributes->set('tenant', $tenant)`).
- **Cross-module `TenantService` helpers:** `signOutboundWebhook(Tenant, int $timestamp, string $rawBody)`, `resolveWebhookUrl(Tenant)`, `resolveRedirectUrl(Tenant)`.
- **Seeder:** Idempotent `TenantDatabaseSeeder` keyed on `app_id` creating a sample Sandbox tenant (e.g. `sig-connect`) bound to `e2pay` when `e2pay` sandbox credentials are configured (or without failing tests when unconfigured).

## Testing Decisions

- **Testing seams:**
  - Admin HTTP seam: Feature tests for `/api/v1/admin/tenants*` verifying CRUD, mutable `environment` and `paymentGatewayId` switching, `422` rejection on inactive/unconfigured gateway environments, one-time `secretKey` exposure, zero secret exposure on `GET`, key rotation revocation, and RBAC enforcement.
  - S2S Middleware seam: Feature tests sending signed, unsigned, expired, tampered-body, wrong-prefix, and inactive-tenant requests through `tenant.signature`.
  - Service seam: Unit/feature tests for `TenantService` webhook signing and URL resolution.
- **Modules tested:** `Tenant`.
- **Prior art:** Existing `Tenant` Admin API and S2S signature middleware feature tests.

## Out of Scope

- Dual-key grace period rotation (rotation revokes the old key immediately).
- Per-tenant IP allowlisting.
- Per-tenant subset channel allowlists (all active channels of the bound **PaymentGateway** are inherited automatically).

## Further Notes

Because `Tenant.environment` and `Tenant.payment_gateway_id` are mutable (ADR 0004), the `Payment` module MUST snapshot both values on each `Payment` record at creation time rather than reading them from `$payment->tenant` later.
