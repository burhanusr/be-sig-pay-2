# Gateway Module Specification

**Status:** ready-for-agent

## Problem Statement

The legacy `Vendor` module splits gateway configuration across five tables (`vendors`, `vendor_accounts`, `payment_methods`, `payment_channels`, `vendor_channels`), includes a synthetic `Simulator` vendor, and makes channel active flags read-only in the Admin API. This overcomplicates the domain because in SIG Pay each registered merchant account on a third-party payment gateway is a single **PaymentGateway** covering both `sandbox` and `production`, each **PaymentGateway** owns its own **PaymentChannel** list directly, and operations staff need to toggle `is_active` during bank/channel outages while keeping gateway registration and secret credentials strictly on the server.

## Solution

Replace the `Vendor` module with a streamlined `Gateway` module built around two tables (`payment_gateways` and `payment_channels`), server-side `.env` credential management keyed by `code` and `Environment` (with a `driver` field so adding a new merchant account in `.env` + config adds a new **PaymentGateway** without changing adapter code), Admin API read and operational `is_active` toggle endpoints, and a `PaymentGatewayAdapterInterface` implemented by `E2PayAdapter` (Direct Server 1.4.0 for non-card channels and E2Pay Hosted Payment Page for `CREDIT_CARD`).

## User Stories

1. As a backend engineer, I want each **PaymentGateway** to represent one server-registered merchant account covering both `sandbox` and `production`, so that I do not maintain redundant `Vendor` and `VendorAccount` layers.
2. As a backend engineer, I want all **PaymentGateway** registration and credentials (`merchantId`, `verifyKey`, `secretKey`, host overrides) to live exclusively in server `.env` and config, so that secrets are never stored in the database or exposed to frontend/HTTP payloads.
3. As a backend engineer, I want each configured **PaymentGateway** to pair a unique `code` with a `driver` (such as `code: e2pay, driver: e2pay`), so that adding another merchant account in `.env` + config and running the seeder creates a new **PaymentGateway** and its channels automatically without altering adapter code.
4. As a backend engineer, I want each **PaymentGateway** to own its **PaymentChannel** records directly with standardized UI metadata (`category`, `name`, `icon`, `min_amount`, `max_amount`, `default_expiry_minutes`, `supports_cancel`, `sort_order`, `is_active`), so that the Hosted Payment Page renders any gateway's channels uniformly without cross-gateway mapping tables.
5. As an admin user with `gateways.view`, I want to list and inspect registered **PaymentGateway** records along with their non-secret `configuredEnvironments` (`["sandbox", "production"]`), `isActive` flag, and channel counts, so that I can verify which gateways and environments are ready on this server.
6. As an admin user with `gateways.view`, I want to list **PaymentChannel** records filtered by gateway, category, active state, or search query, so that I can audit supported payment options and limits.
7. As a `super_admin` with `gateways.manage`, I want to toggle `isActive` on a **PaymentGateway** or an individual **PaymentChannel**, so that I can disable a gateway or bank channel during maintenance without redeploying the server.
8. As an `operator` or `viewer`, I want attempts to toggle **PaymentGateway** or **PaymentChannel** status to be rejected with `403 Forbidden`, so that only `super_admin` can alter global availability.
9. As a `Tenant` or `Payment` service, I want to validate whether a **PaymentGateway** is active and has complete `.env` credentials for a given **Environment**, so that misconfigured bindings fail fast with `422` and runtime calls fail closed.
10. As a `Payment` service, I want to query all active **PaymentChannel** records for a **PaymentGateway** filtered by transaction amount (`min_amount <= amount <= max_amount`), so that Hosted Checkout shows only eligible channels.
11. As a `Payment` service executing a non-card E2Pay charge (`VA`, `QRIS`, `EWALLET`, `OTC`, `IB`, `BNPL`), I want `E2PayAdapter` to call E2Pay Direct Server 1.4.0 for the specified **Environment** and return standardized instruction data (`VA_NUMBER`, `QR_STRING`, `PAYMENT_CODE`, `REDIRECT_URL`, or `FORM_POST`).
12. As a `Payment` service executing an E2Pay `CREDIT_CARD` charge, I want `E2PayAdapter` to produce a signed E2Pay Hosted Payment Page `FORM_POST` payload without making an S2S charge call or touching card PAN/CVV.
13. As a `Payment` service receiving an inbound E2Pay webhook or browser redirect, I want `E2PayAdapter` to verify both `domain` and two-step MD5 `skey` using the environment-scoped `secretKey`, parse the canonical status, and produce the required E2Pay ACK (`CBTOKEN:MPSTATOK` for `nbcb=1` or `200 OK` plus `treq=1` post-back to `returnipn.php` for `nbcb=2` and browser returns).
14. As a `Payment` service reconciling a pending E2Pay attempt, I want `E2PayAdapter` to query `q_by_tid.php` (when `gatewayReferenceId` exists) or `q_by_oid.php` (when `gatewayReferenceId` is null), verify `VrfKey`, map record-not-found codes (`Q203`/`Q303`/`Q00005`) to `PENDING`, and return canonical status.
15. As a `Payment` service switching or cancelling a pending E2Pay attempt, I want `E2PayAdapter` to call `VoidPendingCash` (OTC) or `VoidPendingNonCash` (other non-card channels) on a best-effort basis without throwing, and report unsupported cancellation for `CREDIT_CARD`.

## Implementation Decisions

- **Module replacement:** Create `Gateway` module (`Modules/Gateway`) and completely remove legacy `Vendor` module, `VendorAccount`, `PaymentMethod`, `VendorChannel`, and `Simulator` artifacts (per ADR 0001 and ADR 0002).
- **Database schema:**
  - `payment_gateways`: `id` (UUID PK), `code` (unique string, e.g. `e2pay_default`), `driver` (string, backed Enum `GatewayDriver`, starting with `e2pay_default`), `name` (string), `is_active` (boolean, indexed), timestamps.
  - `payment_channels`: `id` (UUID PK), `payment_gateway_id` (UUID FK → `payment_gateways.id`, cascade on delete), `code` (string, unique per `(payment_gateway_id, code)`), `category` (string, backed Enum `PaymentChannelCategory`: `VA`, `QRIS`, `EWALLET`, `OTC`, `CARD`, `IB`, `BNPL`), `name` (string), `icon` (string, standardized slug e.g. `bca`, `qris`, `ovo`, `credit-card`), `min_amount` (bigint unsigned), `max_amount` (nullable bigint unsigned), `default_expiry_minutes` (int unsigned), `supports_cancel` (boolean), `sort_order` (int unsigned), `is_active` (boolean, indexed), timestamps.
- **Server-side configuration & seeding:**
  - Gateway configuration defines default driver host constants and paths plus a `gateways` map keyed by `PaymentGateway.code` containing `driver`, `name`, `sandbox` credentials, and `production` credentials read exclusively from `env()` inside config.
  - An environment is considered configured for a gateway only when every required credential for its `driver` in that environment is non-empty (for `e2pay_default`: `merchant_id`, `verify_key`, `secret_key`).
  - Seeder is idempotent: upserts `payment_gateways` from server config and seeds default `payment_channels` per gateway driver (preserving existing `is_active` overrides on re-seed if already present, or initializing `credit` inactive by default per E2Pay protocol reference).
- **Admin API surface (`/api/v1/admin/*`, `auth:sanctum`):**
  - `GET /api/v1/admin/gateways` (`gateways.view`) — paginated list with `isActive`, `driver`, `search`, sort allow-list; returns `configuredEnvironments` array and `channelsCount`, never env var names or secrets.
  - `GET /api/v1/admin/gateways/{id}` (`gateways.view`) — gateway detail including its `channels` and `configuredEnvironments`.
  - `PUT /api/v1/admin/gateways/{id}/status` (`gateways.manage`) — toggles `{ "isActive": boolean }`.
  - `GET /api/v1/admin/payment-channels` (`gateways.view`) — paginated list with `paymentGatewayId`, `category`, `isActive`, `search`.
  - `PUT /api/v1/admin/payment-channels/{id}/status` (`gateways.manage`) — toggles `{ "isActive": boolean }`.
- **Cross-module `GatewayService` seam & `PaymentGatewayAdapterInterface`:**
  - Concrete `GatewayService` provides: `assertGatewayReadyForEnvironment(PaymentGateway, Environment)`, `configuredEnvironments(PaymentGateway)`, `getAvailableChannels(PaymentGateway, int $amount)`, `resolveActiveChannel(PaymentGateway, string $channelCode, int $amount)`, and `adapterFor(PaymentGateway)`.
  - `PaymentGatewayAdapterInterface` defines explicit `Environment`-parameterized methods: `charge(...)`, `checkStatus(...)`, `cancel(...)`, `verifyAndParseWebhook(...)`, `acknowledgeWebhook(...)`, using dedicated value objects in `Gateway` module's `Data` namespace (`GatewayChargeRequest`, `GatewayChargeResponse`, `GatewayStatusResponse`, `GatewayCancelRequest`, `GatewayCancelResponse`, `ParsedGatewayWebhook`).
  - `E2PayAdapter` implements exact Direct Server 1.4.0, Hosted CC (`FORM_POST`), `skey` verification, `returnipn.php` (`treq=1`) / `CBTOKEN:MPSTATOK` ACK, `q_by_tid` / `q_by_oid`, and `VoidPendingCash` / `VoidPendingNonCash` formulas per E2Pay protocol reference.

## Testing Decisions

- **Testing seams:**
  - Admin HTTP seam: Feature tests hitting `/api/v1/admin/gateways*` and `/api/v1/admin/payment-channels*` with `super_admin`, `operator`, and `viewer` tokens verifying filtering, RBAC enforcement, `isActive` toggling, and zero secret leakage.
  - Service & Seeder seam: Feature tests verifying idempotent seeding, multi-account config registration (`code` + `driver`), `configuredEnvironments` calculation, fail-closed credential checks, and amount-filtered eligible channels.
  - Adapter HTTP boundary seam: Feature tests using Laravel `Http::fake()` against `E2PayAdapter` covering sandbox vs production host resolution, Direct Server MD5 signature & instruction extraction (`VA_NUMBER`, `QR_STRING`, `PAYMENT_CODE`, `REDIRECT_URL`, `FORM_POST`), Hosted CC `vcode` (standard & extended), `skey` verification & domain mismatch rejection, `nbcb=1`/`nbcb=2`/return ACK, `q_by_tid`/`q_by_oid` requery (JSON + plain-text fallback + `Q203`→`PENDING`), and best-effort `VoidPendingCash`/`VoidPendingNonCash`.
- **Modules tested:** `Gateway`.
- **Prior art:** Existing adapter and admin API feature test patterns in the codebase (SQLite `:memory:` + `Http::fake()`).

## Out of Scope

- Admin UI endpoints to create, delete, or edit `PaymentGateway` credentials or `PaymentChannel` protocol codes.
- Midtrans and Xendit adapter implementations (Phase 2+; interface and `GatewayDriver` enum are ready for them).
- Post-payment refund API calls to E2Pay (`/RMS/API/refundAPI/*`).

## Further Notes

Keep `gateway_order_id` strictly `<= 32` characters and format amounts with 2 decimal places (`number_format($amount, 2, '.', '')`) across all E2Pay requests, as documented in the E2Pay protocol reference.
