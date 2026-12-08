# Vendor Module Specification

> **Status:** Ready for Implementation  
> **Module:** `Vendor`  
> **Related Docs:** [GLOSSARY.md](../GLOSSARY.md) · [ARCHITECTURE.md](../ARCHITECTURE.md) · [API_CONTRACT.md](../API_CONTRACT.md) · [ADR 0001](../adr/0001-separate-payment-and-payment-attempt.md) · [ADR 0002](../adr/0002-vendor-agnostic-methods-and-routing-seam.md) · [ADR 0003](../adr/0003-api-error-contract-and-exception-handling.md)

## Problem Statement

SIG Pay connects internal PT Saraswanti Indo Genetech applications (**Tenant**) to multiple external payment gateways (**Vendor**), starting with an internal simulator (`simulator`) and E2Pay/Fiuu (`e2pay_fiuu`), with future expansion to gateways such as Midtrans and Xendit. Without a dedicated, cleanly structured `Vendor` module, vendor credentials risk leaking or being accidentally overwritten, channel naming becomes tightly coupled to one vendor's proprietary codes, Sandbox and Production credentials cannot be safely isolated across multiple merchant accounts, and downstream modules (**Tenant** and **Payment**) would leak vendor-specific HTTP, signature, and callback logic across module boundaries.

## Solution

Build the `Vendor` module as the single source of truth for:
1. A seeded master **Vendor** registry with a global kill-switch per **Vendor**.
2. Multi-account, environment-isolated **VendorAccount** management with encrypted credentials, per-vendor credential validation, safe partial updates, and secret-free read responses.
3. A two-tier canonical payment catalog separating **PaymentMethod** (grouped payment types such as `VA`, `QRIS`, `EWALLET`) from **PaymentChannel** (specific channels such as `VA_BCA`, `EWALLET_OVO`, `QRIS`), mapped to each **Vendor** through **VendorChannel** with operational bounds (`minAmount`, `maxAmount`, `defaultExpiryMinutes`, `supportsCancel`).
4. A clean, decoupled `VendorAdapterInterface` backed by `SimulatorAdapter` and `E2PayFiuuAdapter` (Fiuu Direct Server 1.4.0 only, zero PAN/CVV for `CREDIT_CARD`) so `Payment` and `Tenant` stay completely vendor-agnostic.

## User Stories

### Master Vendor Registry
1. As an admin with `vendors.view`, I want to list all registered **Vendor** entries with pagination, search, sorting, and `isActive` filtering, so that I can see which external gateways are available in SIG Pay.
2. As an admin with `vendors.view`, I want to view the detail of a single **Vendor** including its account count and supported **VendorChannel** mappings, so that I can inspect its operational status.
3. As a `super_admin` with `vendors.manage`, I want to toggle a **Vendor**'s `isActive` status as an emergency global kill-switch, so that I can immediately stop new payments from routing to a degraded or compromised gateway.
4. As an admin, I want **Vendor** master records to be managed as a seeded registry tied to real adapter implementations rather than created or deleted arbitrarily via API, so that invalid or adapter-less vendors can never exist in the database.

### VendorAccount Management & Credential Hygiene
5. As an admin with `vendors.view`, I want to list **VendorAccount** records with pagination, search, sorting, and filtering by `vendorId`, `environment`, and `isActive`, so that I can audit all configured Sandbox and Production merchant accounts.
6. As an admin with `vendors.view`, I want to view the detail of a single **VendorAccount**, so that I can inspect its linked **Vendor**, environment, status, and which credential keys have been configured.
7. As a `super_admin` with `vendors.manage`, I want to create multiple **VendorAccount** records under the same **Vendor** and `environment`, so that SIG can operate multiple merchant IDs (e.g., per business unit or routing rule) without mixing credentials.
8. As a `super_admin` with `vendors.manage`, I want `VendorAccount` creation to strictly validate required credential keys according to the chosen **Vendor** (for example, `merchantId`, `verifyKey`, and `secretKey` with optional `paymentBaseUrl`, `apiBaseUrl`, and `extendedVcode` for `e2pay_fiuu`; optional `webhookSecret` for `simulator`), so that misconfigured merchant accounts are caught upfront.
9. As a `super_admin` with `vendors.manage`, I want `VendorAccount` creation for the `simulator` **Vendor** to be restricted exclusively to `environment = sandbox` and rejected for `production`, so that a Production **Tenant** can never accidentally route real customer payments to the simulator.
10. As a `super_admin` with `vendors.manage`, I want all **VendorAccount** credentials to be stored encrypted at rest and never returned in any `GET` list or detail response (exposing only `configuredCredentialKeys`), so that merchant secrets cannot leak through API responses or logs.
11. As a `super_admin` with `vendors.manage`, I want to update a **VendorAccount**'s `name`, `credentials`, and `isActive` status while keeping `vendorId` and `environment` immutable after creation, so that historical **PaymentAttempt** records and **Tenant** references remain intact.
12. As a `super_admin` with `vendors.manage`, I want credential updates on a **VendorAccount** to perform a partial merge—only overwriting keys explicitly sent in the request while preserving omitted secret keys—so that I can update one field without re-entering every secret.
13. As a `super_admin` with `vendors.manage`, I want to toggle a **VendorAccount**'s `isActive` status directly even if a **Tenant** currently references it, so that I can immediately disable a compromised account as an emergency kill-switch.

### PaymentMethod, PaymentChannel, & VendorChannel Catalog
14. As an admin with `vendors.view`, I want to list all canonical **PaymentMethod** groups ordered by `sortOrder` along with their **PaymentChannel** counts/items, so that I can review how payment options are grouped for Hosted Checkout.
15. As a `super_admin` with `vendors.manage`, I want to update a **PaymentMethod**'s display `name` and `sortOrder` and toggle its `isActive` status, so that I can control checkout presentation or disable an entire payment category (such as `BNPL` or `CARD`) in one action.
16. As an admin with `vendors.view`, I want to list canonical **PaymentChannel** entries with filters (`paymentMethodId`, `isActive`, `search`) and their mapped **VendorChannel** summaries, so that I can inspect all standard channels supported across SIG Pay.
17. As a `super_admin` with `vendors.manage`, I want to update a **PaymentChannel**'s display `name` and `sortOrder` and toggle its `isActive` status globally, so that I can disable a specific bank or e-wallet across all vendors during bank maintenance.
18. As an admin with `vendors.view`, I want to list **VendorChannel** mappings with filters (`vendorId`, `paymentChannelId`, `isActive`), so that I can inspect vendor channel codes, amount limits, default expiries, and cancellation support.
19. As a `super_admin` with `vendors.manage`, I want to update operational settings (`minAmount`, `maxAmount`, `defaultExpiryMinutes`, `supportsCancel`) and toggle `isActive` on a **VendorChannel**, so that I can tune limits or disable a specific channel on one **Vendor** without affecting other vendors.
20. As an `operator` or `viewer` without `vendors.manage`, I want read access to all `Vendor` admin endpoints while receiving `403 Forbidden` on any create or update action, so that RBAC boundaries are strictly enforced.

### Cross-Module Consumption (`Tenant` & `Payment`)
21. As the `Tenant` or `Payment` module, I want to validate and load an active **VendorAccount** matching a required `environment` (`sandbox` or `production`), so that inactive or wrong-environment accounts are rejected consistently with a domain `BusinessException`.
22. As the `Payment` module (Hosted Checkout), I want to retrieve all currently available **PaymentChannel** options for a resolved **VendorAccount** (optionally filtered by transaction amount), ordered by **PaymentMethod** and **PaymentChannel** `sortOrder`, where all five `is_active` flags (`Vendor`, `VendorAccount`, `PaymentMethod`, `PaymentChannel`, and `VendorChannel`) are enabled, so that customers only see valid, playable payment channels.
23. As the `Payment` module (Direct API & Hosted Checkout), I want to resolve and validate a single **VendorChannel** for a given **VendorAccount**, canonical `paymentChannel` code, and amount, so that inactive chains or out-of-range amounts fail cleanly before calling an external vendor.
24. As the `Payment` module, I want to resolve the concrete `VendorAdapterInterface` implementation for any **Vendor** or **VendorAccount** without knowing vendor-specific classes, so that adding new vendors requires no changes to `Payment`.
25. As the `Payment` module processing an inbound **VendorCallback**, running scheduled reconciliation, or cancelling an existing **PaymentAttempt**, I want adapter operations for existing attempts to keep working even if the **Vendor**, **VendorAccount**, **PaymentMethod**, **PaymentChannel**, or **VendorChannel** was deactivated after the attempt was created, so that in-flight customer payments are never stranded.

### Vendor Adapters (`SimulatorAdapter` & `E2PayFiuuAdapter`)
26. As a developer or QA engineer using `SimulatorAdapter`, I want to charge any of the 20 canonical **PaymentChannel** options and receive deterministic, vendor-agnostic payment instructions (`VA_NUMBER`, `QR_STRING`, `PAYMENT_CODE`, or `REDIRECT_URL`), so that full end-to-end payment flows can be tested offline without external gateway credentials.
27. As a developer or QA engineer using `SimulatorAdapter`, I want simulated status checks, successful cancellations, and fail-closed `X-Simulator-Signature` HMAC-SHA256 callback verification using the account's configured `webhookSecret`, so that callback security and reconciliation behave realistically.
28. As a merchant operator using `E2PayFiuuAdapter`, I want Direct Server 1.4.0 charges to sign requests with the account's encrypted `merchantId` and `verifyKey`, validate and normalize customer phone numbers (rejecting missing or invalid numbers rather than sending blocked dummy sequences), target the configured Fiuu payment host (with optional per-account `paymentBaseUrl` override), preserve `FORM_POST` instructions whenever Fiuu responds with `RequestMethod = POST` and form data across any channel, reject HTTP `200` vendor error payloads cleanly, and return vendor-agnostic payment instructions and expiry timestamps.
29. As a security-compliant payment gateway using `E2PayFiuuAdapter`, I want `CREDIT_CARD` charges to never accept, forward, log, or store card PAN/CVV and instead return a `FORM_POST` instruction (with `vendorReferenceId = null` until Fiuu issues a transaction ID) targeting Fiuu's Hosted Payment Page with channel `credit`, `PaymentExpirationTime`, optional `cancelurl`, and optional extended `vcode` currency hashing (seeded with `is_active = false` and `supports_cancel = false` on `e2pay_fiuu` by default), so that SIG Pay stays out of raw cardholder data scope.
30. As the `Payment` module handling inbound Fiuu callbacks and browser return posts, I want `E2PayFiuuAdapter` to extract `vendorOrderId` prior to loading **VendorAccount**, verify both `domain === merchantId` and the two-step MD5 `skey` signature using the account's `secretKey`, map Fiuu status and error codes (including `error_code` `33` to `EXPIRED` and `36` to `CANCELLED`), return `CBTOKEN:MPSTATOK` on `nbcb=1` callbacks, and perform `treq=1` post-back acknowledgment to `returnipn` on the payment host for `nbcb=2` notifications and Return URL posts.
31. As the `Payment` module reconciling or cancelling E2Pay attempts, I want `E2PayFiuuAdapter` to query Fiuu's API host via `q_by_tid` when `txID` is known or `q_by_oid` when only `vendorOrderId` is known (using `type=2` with plain-text fallback parsing, verifying `VrfKey`, and treating record-not-found `Q203`/`Q303`/`Q00005` as `PENDING`), perform best-effort non-throwing `VoidPendingCash` cancellation for OTC channels (`OTC_ALFAMART`, `OTC_INDOMARET`) and `VoidPendingNonCash` HMAC-SHA256 cancellation for Direct Server non-cash channels, and raise structured `BusinessException` errors (`502`/`503`) on HTTP/timeout/signature/PSQ failures during `charge()` or `checkStatus()` without exposing raw vendor internals to clients.
32. As a developer or operator initializing SIG Pay, I want an idempotent `Vendor` database seeder that seeds the 2 **Vendor** records (`simulator`, `e2pay_fiuu`), 7 **PaymentMethod** groups, 20 **PaymentChannel** entries, all **VendorChannel** mappings, and 1 default `SIG Pay Simulator Default` **VendorAccount** (`sandbox`), without seeding hardcoded E2Pay credentials.

## Implementation Decisions

### Module Scope & Boundary
- All **Vendor** master data, **VendorAccount** management, **PaymentMethod** / **PaymentChannel** / **VendorChannel** catalogs, configuration, and external payment adapters live inside the single `Vendor` module.
- Dependency direction remains strictly one-way (`Tenant --> Vendor`, `Payment --> Vendor`). The `Vendor` module must never import models or services from `Tenant`, `Payment`, or `Webhook`, and must never accept HTTP `Request` or `Response` objects inside Services or Adapters.
- All endpoints adhere to strict `camelCase` JSON inputs/outputs, dedicated Form Requests (including `index` requests), thin Controllers using the `$dto` array pattern, concrete Service injection, mandatory API Resources, and ADR 0003 error handling via `BusinessException` and `ApiExceptionHandler`.

### Database Schema (5 Tables, UUID Primary Keys, SQLite/MySQL Parity)
All enum-like fields use `string` columns paired with PHP backed enums (never MySQL-only `ENUM` columns):
1. **`vendors`**: `id` (UUID PK), `code` (string, unique: `simulator`, `e2pay_fiuu`), `name` (string), `is_active` (boolean, indexed), timestamps.
2. **`vendor_accounts`**: `id` (UUID PK), `vendor_id` (UUID FK -> `vendors.id`, restrict delete), `name` (string), `environment` (string, indexed: `sandbox` | `production`), `credentials` (text, `encrypted:array` cast), `is_active` (boolean, indexed), timestamps. Indexed on `(vendor_id, environment)` without a uniqueness constraint so multiple merchant accounts per vendor and environment are supported.
3. **`payment_methods`**: `id` (UUID PK), `code` (string, unique: `VA`, `QRIS`, `EWALLET`, `OTC`, `CARD`, `IB`, `BNPL`), `name` (string), `sort_order` (unsigned integer, indexed), `is_active` (boolean, indexed), timestamps.
4. **`payment_channels`**: `id` (UUID PK), `payment_method_id` (UUID FK -> `payment_methods.id`, restrict delete), `code` (string, unique), `name` (string), `sort_order` (unsigned integer, indexed), `is_active` (boolean, indexed), timestamps.
5. **`vendor_channels`**: `id` (UUID PK), `vendor_id` (UUID FK -> `vendors.id`, restrict delete), `payment_channel_id` (UUID FK -> `payment_channels.id`, restrict delete), `vendor_channel_code` (string), `min_amount` (unsigned big integer, default `0`), `max_amount` (unsigned big integer, nullable), `default_expiry_minutes` (unsigned integer), `supports_cancel` (boolean, default `false`), `is_active` (boolean, indexed), timestamps. Unique composite constraint on `(vendor_id, payment_channel_id)`.

### Domain Rules & Guardrails
- **Five-Level Active Resolution**: For new payment creation and Hosted Checkout listing, a channel is available for a **VendorAccount** only when `vendor.is_active`, `vendor_account.is_active`, `payment_method.is_active`, `payment_channel.is_active`, and `vendor_channel.is_active` are all `true`, and (when an amount is supplied) `amount >= vendor_channel.min_amount` and (`max_amount` is null or `amount <= max_amount`).
- **Existing-Attempt Resilience**: Deactivating any of the five `is_active` flags blocks only new channel listings and new charges. Callback extraction/verification, status reconciliation (`checkStatus`), and `cancel` for already-created **PaymentAttempt** records must still execute via the attempt's `VendorAccount`.
- **Kill-Switch Semantics**: Toggling `isActive` to `false` on a **Vendor** or **VendorAccount** is always permitted immediately even while referenced by a **Tenant**; downstream runtime calls fail explicitly with `BusinessException` (e.g., `VENDOR_INACTIVE`, `VENDOR_ACCOUNT_INACTIVE`).
- **Simulator Sandbox Guardrail**: Creating a **VendorAccount** whose **Vendor** has code `simulator` with `environment = production` is rejected (`422` validation or `BusinessException` `SIMULATOR_PRODUCTION_FORBIDDEN`).
- **VendorAccount Immutability & Credentials**:
  - `vendorId` and `environment` cannot be modified via `PUT`.
  - Per-vendor credential validation on `POST`:
    - `e2pay_fiuu`: requires `merchantId`, `verifyKey`, `secretKey` (non-empty strings); optional `paymentBaseUrl` (valid URL), `apiBaseUrl` (valid URL), and `extendedVcode` (boolean, defaults to `false`).
    - `simulator`: optional `webhookSecret` (string).
  - On `PUT`, incoming `credentials` are merged into the existing decrypted credential array so omitted keys remain intact; keys explicitly sent as `null` or empty string are rejected for required vendor keys.
  - Read responses (`GET` list and detail) never expose raw or decrypted credential values; they expose `configuredCredentialKeys` (an array of configured key names).

### Admin API Contract (`/api/v1/admin/*`, `auth:sanctum` + `can:vendors.view` / `can:vendors.manage`)
All collection endpoints support `page`, `perPage`, `search`, `sortField`, and `sortDirection` inside the standard paginated `response()->success(...)` envelope:
- **Vendors** (seeded registry — no `POST`/`DELETE`):
  - `GET /api/v1/admin/vendors` (`vendors.view`)
  - `GET /api/v1/admin/vendors/{id}` (`vendors.view`)
  - `PUT /api/v1/admin/vendors/{id}/status` (`vendors.manage`, payload `{ "isActive": boolean }`)
- **Vendor Accounts**:
  - `GET /api/v1/admin/vendor-accounts` (`vendors.view`, filters: `vendorId`, `environment`, `isActive`)
  - `POST /api/v1/admin/vendor-accounts` (`vendors.manage`)
  - `GET /api/v1/admin/vendor-accounts/{id}` (`vendors.view`)
  - `PUT /api/v1/admin/vendor-accounts/{id}` (`vendors.manage`)
  - `PUT /api/v1/admin/vendor-accounts/{id}/status` (`vendors.manage`, payload `{ "isActive": boolean }`)
- **Payment Methods** (catalog — no `POST`/`DELETE`):
  - `GET /api/v1/admin/payment-methods` (`vendors.view`)
  - `PUT /api/v1/admin/payment-methods/{id}` (`vendors.manage`, payload `{ "name", "sortOrder" }`)
  - `PUT /api/v1/admin/payment-methods/{id}/status` (`vendors.manage`, payload `{ "isActive": boolean }`)
- **Payment Channels** (catalog — no `POST`/`DELETE`):
  - `GET /api/v1/admin/payment-channels` (`vendors.view`, filters: `paymentMethodId`, `isActive`)
  - `PUT /api/v1/admin/payment-channels/{id}` (`vendors.manage`, payload `{ "name", "sortOrder" }`)
  - `PUT /api/v1/admin/payment-channels/{id}/status` (`vendors.manage`, payload `{ "isActive": boolean }`)
- **Vendor Channels** (mapping — no `POST`/`DELETE`):
  - `GET /api/v1/admin/vendor-channels` (`vendors.view`, filters: `vendorId`, `paymentChannelId`, `isActive`)
  - `PUT /api/v1/admin/vendor-channels/{id}` (`vendors.manage`, payload `{ "minAmount", "maxAmount", "defaultExpiryMinutes", "supportsCancel" }`)
  - `PUT /api/v1/admin/vendor-channels/{id}/status` (`vendors.manage`, payload `{ "isActive": boolean }`)

### Cross-Module `VendorService` & `VendorAdapterInterface` Contracts
- **`VendorService` public operations** (injected directly as a concrete service by `Tenant` and `Payment`):
  - `findActiveAccount(string $vendorAccountId, VendorEnvironment $environment): VendorAccount` — validates existence, matching environment, and active status of both account and parent **Vendor**.
  - `getAvailableChannelsForAccount(VendorAccount $account, ?int $amount = null): Collection` — returns active mapped channels obeying the 5-level active rule and optional amount bounds, ordered by `payment_methods.sort_order` then `payment_channels.sort_order`.
  - `resolveVendorChannel(VendorAccount $account, string $paymentChannelCode, int $amount): VendorChannel` — resolves and validates the active chain and amount bounds before charging.
  - `adapterFor(Vendor|VendorAccount|string $vendor): VendorAdapterInterface` — resolves the concrete adapter by vendor code (`simulator`, `e2pay_fiuu`).
- **`VendorAdapterInterface` contract** (uses `readonly` DTOs owned by `Vendor`):
  - `vendorCode(): string`
  - `charge(VendorAccount $account, VendorChannel $channel, VendorChargeRequest $request): VendorChargeResult` — produces vendor-agnostic `instructionType` (`VA_NUMBER`, `QR_STRING`, `PAYMENT_CODE`, `REDIRECT_URL`, `FORM_POST`), `instructionPayload`, nullable `vendorReferenceId` (`null` when a hosted browser `FORM_POST` has not yet created a vendor-side transaction ID), `expiresAt`, and `rawResponse`. `VendorChargeRequest` also carries optional `cancelUrl` alongside `returnUrl` and `callbackUrl`.
  - `checkStatus(VendorAccount $account, VendorStatusRequest $request): VendorStatusResult` — returns normalized status (`PENDING`, `PAID`, `FAILED`, `EXPIRED`, `CANCELLED`), optional `vendorReferenceId`, and `rawResponse`.
  - `cancel(VendorAccount $account, VendorCancelRequest $request): VendorCancelResult` — **never throws**; accepts `vendorOrderId`, optional `vendorReferenceId`, `paymentChannelCode`, optional `vendorChannelCode`, and `amount`, returning `cancelled: bool`, `supported: bool`, optional reason, and `rawResponse`.
  - `extractCallbackReference(VendorCallbackInput $input): ?string` — extracts `vendorOrderId` from raw headers/body/params before loading **VendorAccount**.
  - `verifyAndParseCallback(VendorAccount $account, VendorCallbackInput $input): ParsedVendorCallback` — verifies cryptographic signature and merchant domain identity using the account's credentials, parses unified status, `vendorOrderId`, `vendorReferenceId`, `amount`, `currency`, and vendor-specific ACK payload/content-type/status code.
  - `acknowledgeCallback(VendorAccount $account, VendorCallbackInput $input): void` — executes any vendor-required post-callback acknowledgment (Fiuu `treq=1` POST-back on `nbcb=2` notifications and Return URL posts; no-op for `nbcb=1` callbacks and adapters that do not require it).

### Adapter Implementations & Config
- **`SimulatorAdapter` (`simulator`)**:
  - Generates deterministic simulated instructions for all 20 canonical channels (`VA_NUMBER` for VA, `QR_STRING` for QRIS, `PAYMENT_CODE` for OTC, `REDIRECT_URL` for E-Wallet/Card/IB/BNPL).
  - Supports cancellation (`cancelled: true`) and status checks (`PENDING`).
  - Verifies `X-Simulator-Signature` via HMAC-SHA256 over the raw callback body using `credentials.webhookSecret`, failing closed (`signatureValid = false`) whenever `webhookSecret` is missing or empty.
- **`E2PayFiuuAdapter` (`e2pay_fiuu`)**:
  - Implements **Fiuu Direct Server 1.4.0** for all non-card channels and **Fiuu Hosted Payment Page** for `CREDIT_CARD`, removing legacy `e2pay_direct_json` and internal `offline_mock` fallbacks completely.
  - Separates Fiuu's two official hosts in `Vendor` module configuration (zero `env()` calls in runtime code):
    - **Payment Host** (`https://pay.fiuu.com` in production, `https://sandbox-payment.fiuu.com` in sandbox; overridable per account via `credentials.paymentBaseUrl`) for Direct Server 1.4.0, Hosted Payment Page, and `returnipn` acknowledgment.
    - **API Host** (`https://api.fiuu.com` in production, `https://sandbox-api.fiuu.com` in sandbox; overridable per account via `credentials.apiBaseUrl`) for status requery (`q_by_tid`, `q_by_oid`) and cancellation (`VoidPendingCash`, `VoidPendingNonCash`).
  - Validates `customerPhone` before charging and throws `BusinessException` with HTTP `422` (`CUSTOMER_PHONE_REQUIRED`) when empty or fewer than 8 numeric digits rather than substituting sequential dummy phone numbers that trigger Fiuu `P04` blocks.
  - On Direct Server 1.4.0 charges, returns `FORM_POST` whenever Fiuu responds with `RequestMethod = POST` and non-empty `RequestData` across any channel (including E-Wallets, Internet Banking, and BNPL), and throws `BusinessException` (`502`, `VENDOR_REQUEST_FAILED`) if an HTTP `200` payload carries vendor error fields (`error_code` / `ErrorCode`) or lacks a valid transaction ID and instruction target.
  - For `CREDIT_CARD` (mapped to Hosted channel `credit`), never accepts or transmits PAN/CVV and returns a `FORM_POST` instruction (with `vendorReferenceId = null`) targeting Fiuu's Hosted Payment Page (`RMS/pay/{merchantId}/`) including `channel = credit`, `PaymentExpirationTime` (ISO-8601 UTC), optional `cancelurl`, and `vcode` supporting optional `credentials.extendedVcode = true` (appending `currency` to the MD5 hash input).
  - Implements `checkStatus()` against the API Host using `q_by_tid` when a numeric Fiuu `txID` (`vendorReferenceId`) is already recorded and automatically falling back to `q_by_oid` (`oID = vendorOrderId`, within Fiuu's 32-character limit) when `txID` is not yet known; sends `domain`, `type=2` (with plain-text `type=0` key-value fallback parsing), and official `skey` order (`md5(txID_or_oID . domain . verifyKey . amount)`); verifies response `VrfKey` using `secretKey`; treats PSQ record-not-found codes (`Q203`, `Q303`, `Q00005`) as `PENDING`; and throws `BusinessException` (`502`/`503`) on other PSQ errors or `VrfKey` mismatch.
  - Implements non-throwing best-effort `cancel()` against the API Host: calls `VoidPendingCash` (`tranID`, `amount`, `merchantID`, `checksum = md5(tranID . amount . merchantID . verifyKey)`) for OTC channels (`OTC_ALFAMART`, `OTC_INDOMARET`), calls `VoidPendingNonCash` (`ReferenceNo`, `TxnChannel`, `TxnAmount`, `MerchantID`, `Signature = hash_hmac('sha256', ReferenceNo . TxnAmount . MerchantID, verifyKey)`) for all Direct Server non-cash channels, and returns `supported: false, cancelled: false` for Hosted `CREDIT_CARD`.
  - `charge()` and `checkStatus()` throw `BusinessException` with HTTP `502` or `503` (`VENDOR_REQUEST_FAILED`, `VENDOR_INVALID_RESPONSE`) on transport/protocol errors and attach raw diagnostic data exclusively to log-only `$context`.
  - Callback verification validates both `payload.domain === credentials.merchantId` and Fiuu's two-step MD5 `skey` with `credentials.secretKey`, maps `status = 00` to `PAID`, `status = 11` with `error_code = 33` to `EXPIRED`, `status = 11` with `error_code = 36` to `CANCELLED`, other `status = 11` to `FAILED`, and `status = 22`/others to `PENDING`, returns `CBTOKEN:MPSTATOK` plain-text ACK specifically when `nbcb = 1`, and posts `treq=1` to `returnipn` on the Payment Host via `acknowledgeCallback()` for `nbcb = 2` notifications and Return URL posts (`nbcb` empty with Fiuu callback fields).

### Initial Seeded Catalog (Idempotent Seeder)
- **2 Vendors**: `simulator` (`SIG Pay Simulator`, active) and `e2pay_fiuu` (`E2Pay / Fiuu`, active).
- **7 PaymentMethods**: `VA` (Virtual Account), `QRIS` (QRIS), `EWALLET` (E-Wallet), `OTC` (Retail / Over The Counter), `CARD` (Credit / Debit Card), `IB` (Internet Banking), `BNPL` (PayLater).
- **20 PaymentChannels**:
  - `VA`: `VA_BCA`, `VA_MANDIRI`, `VA_BRI`, `VA_BNI`, `VA_PERMATA`, `VA_CIMB`, `VA_BSI`
  - `QRIS`: `QRIS`
  - `EWALLET`: `EWALLET_OVO`, `EWALLET_GOPAY`, `EWALLET_DANA`, `EWALLET_SHOPEEPAY`, `EWALLET_LINKAJA`
  - `OTC`: `OTC_ALFAMART`, `OTC_INDOMARET`
  - `CARD`: `CREDIT_CARD`
  - `IB`: `IB_CIMB_OCTO`, `IB_DANAMON`
  - `BNPL`: `BNPL_KREDIVO`, `BNPL_INDODANA`
- **VendorChannels**: Full mappings for `simulator` (all 20 active, `supports_cancel = true`) and `e2pay_fiuu` mapped to official Fiuu codes:
  - Direct Server channels (`supports_cancel = true` via `VoidPendingNonCash` / `VoidPendingCash`): `E2PAY_BCA_VA`, `E2PAY_MANDIRI_VA`, `E2PAY_BRI_VA`, `E2PAY_BNI_VA`, `E2PAY_PERMATA_VA`, `E2PAY_CIMB_VA`, `E2PAY_BSI_VA`, `E2PAY_CIMB_QRIS` (`min_amount = 10000`), `E2PAY_OVO`, `E2PAY_GOPAY` (`min_amount = 10000`), `E2PAY_DANA`, `E2PAY_SHOPEEPAY_JUMPAPP`, `E2PAY_LINKAJA_WCO`, `E2PAY_ALFAMART`, `E2PAY_INDOMARET`, `E2PAY_CIMBOCTOCLICKS_IB`, `E2PAY_DBANKPRO_IB`, `E2PAY_KREDIVO_FN`, and `E2PAY_INDODANA_FN`.
  - Hosted Payment Page channel: `CREDIT_CARD` mapped to `credit` (`min_amount = 10000`, `supports_cancel = false`, `is_active = false` by default).
- **Default VendorAccount**: Seeds 1 default account (`SIG Pay Simulator Default`, `vendor = simulator`, `environment = sandbox`) idempotently; no hardcoded `e2pay_fiuu` credentials are seeded.

### Documentation & Contract Synchronization
- Align existing project documentation (`ARCHITECTURE.md`, `API_CONTRACT.md`, `CODE_STYLE.md`, `ADR 0001`, `ADR 0002`, and Postman collection) so all downstream references use `paymentChannel` / `payment_channel_code`, `VendorChannel`, the master `vendors` table, and `simulator` instead of `mock_sandbox`.

## Testing Decisions

- **What Makes a Good Test**: Tests verify observable external contracts—HTTP status codes, `camelCase` JSON envelopes, `errorCode` values, database state transitions, encrypted credential persistence without response leakage, 5-level active resolution, and outbound HTTP payloads/signature verification—against real SQLite `:memory:` (`RefreshDatabase`). Avoid mocking Eloquent models, repositories, or internal service methods.
- **Testing Seams**:
  1. **HTTP API Seam (Primary for Admin API & RBAC)**: Feature tests calling `/api/v1/admin/{vendors,vendor-accounts,payment-methods,payment-channels,vendor-channels}` with authenticated Sanctum users (`super_admin`, `operator`, `viewer`, and inactive users) to test the full middleware/validation/controller/service/resource/exception pipeline:
     - CRUD, pagination/filtering/sorting, and `403` enforcement for non-`super_admin` mutations.
     - `VendorAccount` per-vendor credential validation, `simulator` production rejection, `vendorId`/`environment` immutability on `PUT`, partial credential merge preserving omitted secrets, and absence of raw secret values in `GET` responses (`configuredCredentialKeys` only).
     - Kill-switch status toggles on `Vendor`, `VendorAccount`, `PaymentMethod`, `PaymentChannel`, and `VendorChannel`.
  2. **`VendorService` & `VendorAdapterInterface` + `Http::fake()` Seam (Primary for Cross-Module Resolution & Adapters)**:
     - Direct tests against `VendorService` with real seeded DB rows verifying 5-level `is_active` filtering, amount `min_amount`/`max_amount` enforcement, `findActiveAccount` environment/status guards, and adapter resolution.
     - Direct tests against `SimulatorAdapter` covering all channel instruction types, cancellation, status check, and fail-closed `X-Simulator-Signature` verification (valid signature, wrong signature, missing `webhookSecret`).
     - Direct tests against `E2PayFiuuAdapter` using Laravel's `Http::fake()` as the sole external boundary covering dual-host routing (`paymentBaseUrl` vs `apiBaseUrl` defaults and per-account overrides), Direct Server 1.4.0 charges (VA, QRIS, E-Wallet `FORM_POST`, OTC, HTTP `200` vendor error rejection, and `422 CUSTOMER_PHONE_REQUIRED` guard), `CREDIT_CARD` hosted `FORM_POST` (`channel = credit`, `vendorReferenceId = null`, `PaymentExpirationTime`, `cancelUrl`, standard vs `extendedVcode` MD5, zero PAN/CVV), `checkStatus` (`q_by_tid` vs `q_by_oid` fallback, JSON `type=2` and plain-text `type=0` parsing, `VrfKey` validation, and `Q203`/`Q303`/`Q00005` -> `PENDING`), best-effort non-throwing `cancel` (`VoidPendingCash` for OTC, `VoidPendingNonCash` HMAC-SHA256 for Direct Server non-cash, unsupported Hosted `CREDIT_CARD`, and transport failures), two-step callback extraction + `domain` & `skey` verification + `error_code` `33`/`36` mapping + `nbcb`-specific ACK (`CBTOKEN:MPSTATOK` on `nbcb=1`) + `acknowledgeCallback` `treq=1` post-back on `nbcb=2` and Return URL posts, and HTTP 5xx/timeout/invalid-response mapping to `BusinessException` (`502`/`503`).
     - Verification that callback verification, `checkStatus`, and `cancel` still succeed for an existing `VendorAccount` even when the `Vendor`, `VendorAccount`, `PaymentMethod`, `PaymentChannel`, or `VendorChannel` is deactivated.
  3. **Seeder Seam**: Calling the `Vendor` database seeder twice consecutively to verify idempotency and exact seeded counts (`2` vendors, `7` payment methods, `20` payment channels, `40` vendor channels, `1` default simulator account).
- **Prior Art**: Follows the existing feature-test conventions established in `Modules/Auth` (`RefreshDatabase`, SQLite `:memory:`, Sanctum token authentication, `BusinessException` `errorCode` assertions, and repeated-run seeder idempotency tests) and root exception handler tests (`ApiExceptionHandler` envelope parity).

## Out of Scope

- Per-`VendorAccount` channel activation overrides (deferred until multi-MID deployments require distinct channel subsets under the same **Vendor**).
- Additional gateway adapters (`Midtrans`, `Xendit`, or direct bank BI-SNAP integrations) beyond `simulator` and `e2pay_fiuu`.
- Transaction fee / MDR calculation, surcharge rules, and financial settlement reconciliation.
- Automated vendor health-check polling or circuit-breaker dashboards.
- `Tenant`, `Payment`, and `Webhook` module implementations (covered in their own subsequent specs).

## Further Notes

- Downstream specs for `Tenant`, `Payment`, and `Webhook` should reference `paymentChannel` (`payment_channel_code`) and `VendorAccount` (`vendor_id` FK) consistently with this spec and [GLOSSARY.md](../GLOSSARY.md).
- Keep the `Vendor` module free of any hardcoded fallback credentials or offline mocks inside real gateway adapters (`E2PayFiuuAdapter`); all offline testing flows through `simulator`.
