# E2Pay / Fiuu Protocol Reference (SIG Pay Scope)

Authoritative protocol reference distilled from `docs/e2pay-documents/` (*Fiuu API Spec for Merchant v13.97* and *RazerMS API v2.2 Postman Collection*) for SIG Pay's two active integration modes:
- **Direct Server 1.4.0** — all non-card Indonesia channels (`VA`, `QRIS`, `EWALLET`, `OTC`, `IB`, `BNPL`).
- **Hosted Payment Page** — `CREDIT_CARD` (`channel = credit`, browser `FORM_POST`, zero PAN/CVV on SIG Pay).

> **Parameter-casing alert:** Fiuu uses different parameter names for the same concept across endpoints (`MerchantID` vs `merchant_id` vs `merchantID` vs `domain`; `ReferenceNo` vs `orderid` vs `oID`; `TxnID` vs `tranID` vs `txID` vs `TranID`; `Signature` vs `vcode` vs `skey` vs `checksum` vs `VrfKey`). Match the exact casing in each section below.

---

## 1. Hosts, Credentials, & Cross-Cutting Rules

### Two Separate Hosts
Fiuu splits payment-flow endpoints from merchant query/void APIs onto distinct hosts:

| Host Role | Production | Sandbox | Endpoints Served |
|---|---|---|---|
| **Payment Host** | `https://pay.fiuu.com` | `https://sandbox-payment.fiuu.com` | Direct Server (`/RMS/API/Direct/1.4.0/index.php`), Hosted Pay (`/RMS/pay/{MerchantID}/`), IPN ACK (`/RMS/API/chkstat/returnipn.php`), Channel Status (`/RMS/API/chkstat/channel_status.php`) |
| **API Host** | `https://api.fiuu.com` | `https://sandbox-api.fiuu.com` | Requery (`/RMS/q_by_tid.php`, `/RMS/query/q_by_oid.php`, `/RMS/API/gate-query/index.php`), Void (`/RMS/API/VoidPendingCash/index.php`, `/RMS/API/VoidPendingNonCash/index.php`) |

*(Legacy regional aliases such as `pg.e2pay.co.id`, `pg-sandbox.e2pay.co.id`, or `sandbox-pay.fiuu.com` are supported per `VendorAccount.code` via optional server-side `payment_base_url` / `api_base_url` overrides in `Modules/Vendor/config/config.php`.)*

### Credentials (Server-Side `.env` → `Modules/Vendor/config/config.php`, ADR 0005)
All E2Pay/Fiuu secrets and host overrides live exclusively in server `.env` variables mapped explicitly by `VendorAccount.code` (e.g., `e2pay_sandbox`, `e2pay_production`) in `Modules/Vendor/config/config.php` — never persisted in the database or sent via HTTP payloads. Direct Server 1.4.0 and Hosted Payment Page (`CREDIT_CARD`) share the same Merchant ID and key pair per account `code`:
- **`merchantId`** *(mandatory, e.g., `E2PAY_{ENV}_MERCHANT_ID`)*: Fiuu Merchant ID (`SB_*` in sandbox). Passed as `MerchantID`, `merchant_id`, `merchantID`, or `domain` depending on endpoint.
- **`verifyKey`** *(mandatory, e.g., `E2PAY_{ENV}_VERIFY_KEY`)*: Outbound request signing key (used to compute `Signature`, `vcode`, requery `skey`, and void `checksum` / `Signature`).
- **`secretKey`** *(mandatory, e.g., `E2PAY_{ENV}_SECRET_KEY`)*: Inbound response verification key (used to verify callback/notification/return `skey` and requery `VrfKey`).
- **`extendedVcode`** *(optional boolean, default `false`, e.g., `E2PAY_{ENV}_EXTENDED_VCODE`)*: Appends `{currency}` to Hosted Payment Page `vcode` when *"Use extended format for Verify Payment"* is enabled in the Fiuu Merchant Portal.
- **`paymentBaseUrl` / `apiBaseUrl`** *(optional URLs)*: Per-account host overrides in server config (defaulting to environment Payment/API Host URLs).

### Shared Formatting & Invariants
- **Amount format**: Always 2 decimal places with `.` and no thousands separator (`number_format($amount, 2, '.', '')`, e.g. `"500000.00"`), even for `IDR`.
- **Order ID length (`<= 32` chars)**: Payment endpoints allow 40 chars, whereas `q_by_oid.php` (`oID`) and `VoidPendingNonCash` (`ReferenceNo`) enforce **max 32 alphanumeric/dash chars**. Keep `vendor_order_id` (`ATT-{ULID}`, 30 chars) at or under 32 chars.
- **Buyer phone (`P04` fraud filter)**: Pass 8–14 numeric digits from a real customer phone number. Fiuu error `P04` blocks sequential dummy numbers such as `0123456789` / `081234567890`; reject missing/short phone numbers with `422` before calling Fiuu.
- **HTTP client header**: Send `application/x-www-form-urlencoded` with an explicit `User-Agent` (configured default: `curl`).

---

## 2. Direct Server 1.4.0 Charge (Non-Card Channels)

- **Endpoint**: `POST {PaymentHost}/RMS/API/Direct/1.4.0/index.php` (`application/x-www-form-urlencoded`)
- **Hash formula**:
  ```text
  Signature = md5( "{TxnAmount}{MerchantID}{ReferenceNo}{VerifyKey}" )
  ```

### Request Fields
| Field | M/O | Value / Rule |
|---|---|---|
| `MerchantID` | M | `credentials.merchantId` |
| `ReferenceNo` | M | `vendor_order_id` (`<= 32` chars) |
| `TxnType` | M | `"SALS"` (one-time sale/capture) |
| `TxnChannel` | M | Uppercase Direct Server channel code (see Section 7, e.g. `E2PAY_BCA_VA`, `E2PAY_CIMB_QRIS`) |
| `TxnCurrency` | M | `"IDR"` (ISO-4217) |
| `TxnAmount` | M | 2-decimal string (`"150000.00"`) |
| `CustName` | M | Buyer full name |
| `CustEmail` | M | Valid buyer email |
| `CustContact` | M | Normalized numeric phone (8–14 digits, non-sequential) |
| `CustDesc` | M | Alphanumeric order description (avoid special characters blocked by Fiuu WAF) |
| `Signature` | M | Lowercase 32-char MD5 hex |
| `ReturnURL` | M | SIG Pay backend browser-return endpoint (`POST|GET /api/v1/callbacks/vendors/e2pay_fiuu/return`) |
| `NotificationURL` | O | SIG Pay S2S callback endpoint (`POST /api/v1/callbacks/vendors/e2pay_fiuu`) |
| `CallbackURL` | O | SIG Pay S2S callback endpoint (`POST /api/v1/callbacks/vendors/e2pay_fiuu`) |

### Response Structure & Instruction Mapping
Fiuu returns JSON `{ MerchantID, ReferenceNo, TxnType, TxnID, TxnChannel, TxnCurrency, TxnAmount, TxnData }` where `TxnData` holds `{ RequestURL, RequestMethod, RequestType, RequestData }`:
- **`RequestType` values**: `RESPONSE` (final inline instruction: VA, QRIS, OTC), `REDIRECT`, or `POPUP` (E-Wallets, IB, BNPL).
- **Instruction extraction order**:
  1. `TxnData.RequestData.VirtualAccountAssigned` (or `va_number`) → `VA_NUMBER`
  2. `TxnData.RequestData.QRCode` (or `qr_string`) → `QR_STRING`
  3. `TxnData.RequestData.PaymentCode` → `PAYMENT_CODE`
  4. `TxnData.RequestMethod === "POST"` with non-empty `TxnData.RequestData` → **`FORM_POST`** (`actionUrl = RequestURL`, `method = "POST"`, `fields = RequestData`) — required for POST-based E-Wallet/IB/BNPL redirects so `RequestData` is submitted rather than dropped.
  5. Otherwise non-empty `TxnData.RequestURL` → `REDIRECT_URL`.
- **`ExpireDate`**: When `TxnData.RequestData.ExpireDate` is a 14-digit string (`YYYYMMDDHHmmss`), parse it; otherwise fall back to requested/channel expiry.
- **HTTP 200 application errors**: Fiuu frequently returns HTTP `200` on business/signature errors (`error_code` / `ErrorCode` / `status: false`, or empty `TxnID` without valid instruction data). Detect these and raise a `502` `VENDOR_REQUEST_FAILED` `BusinessException`.

---

## 3. Hosted Payment Page (`CREDIT_CARD` — Zero PAN/CVV)

- **Browser target**: `POST {PaymentHost}/RMS/pay/{MerchantID}/` (trailing slash `/` after `{MerchantID}` is mandatory for `POST` per spec p.25).
- **Server-side behavior**: No S2S HTTP call is made during `charge()`. SIG Pay returns `instructionType = "FORM_POST"` with `vendorReferenceId = null` (Fiuu assigns `tranID` only after the buyer submits the hosted card form).
- **Hash formula (`vcode`)**:
  - Standard (`extendedVcode = false`):
    ```text
    vcode = md5( "{amount}{merchantId}{orderid}{verifyKey}" )
    ```
  - Extended (`extendedVcode = true` — required when *"Use extended format for Verify Payment"* is ticked in Fiuu Merchant Portal; mismatch causes `P03`):
    ```text
    vcode = md5( "{amount}{merchantId}{orderid}{verifyKey}{currency}" )
    ```

### Form Fields (`instructionPayload.fields`)
| Field | M/O | Value / Rule |
|---|---|---|
| `merchant_id` | O | `credentials.merchantId` (also in URL path) |
| `amount` | M | 2-decimal string (`"150000.00"`) |
| `orderid` | M | `vendor_order_id` (`<= 32` chars) |
| `currency` | M | `"IDR"` |
| `channel` | O | `"credit"` (standard Visa/Mastercard hosted channel; multi-currency variants use `creditT`/`creditAI`) |
| `bill_name` | M | Buyer full name (alphanumeric, max 128 chars) |
| `bill_email` | M | Valid buyer email (max 128 chars) |
| `bill_mobile` | M | Normalized numeric phone (8–14 digits, non-sequential) |
| `bill_desc` | M | Alphanumeric order description |
| `country` | O | `"ID"` (ISO-3166 alpha-2) |
| `vcode` | M | Lowercase 32-char MD5 hex |
| `returnurl` | O | SIG Pay backend browser-return endpoint (must be registered in Fiuu Merchant Portal if domain differs) |
| `callbackurl` | O | SIG Pay S2S callback endpoint (serves as both Callback & Notification URL on Hosted Page) |
| `cancelurl` | O | Redirect URL when buyer clicks "Cancel" on Fiuu's page before paying |
| `PaymentExpirationTime` | O | ISO-8601 UTC timestamp (`YYYY-MM-DDTHH:mm:ssZ`); Fiuu auto-fails expired sessions and auto-refunds late approvals |

- **Iframe restriction**: Banks block cross-origin 3DS frames; always navigate top-level or popup window (never embed in an `<iframe>`).

---

## 4. The 3 Inbound Endpoints, `skey` Verification, & IPN ACK

Fiuu delivers payment outcomes across three endpoints using `application/x-www-form-urlencoded` **HTTP `POST`** (values are raw, not URL-encoded before hashing):

| Endpoint | `nbcb` Value | Trigger | Required ACK |
|---|---|---|---|
| **Callback URL** | `"1"` | Deferred / cash / status-change S2S webhook (retries 3x every 15m if unacknowledged) | Respond HTTP `200` `text/plain` with exact body `CBTOKEN:MPSTATOK` (no quotes/HTML) |
| **Notification URL** | `"2"` | Real-time S2S webhook for all integrations | Respond HTTP `200` (`OK`) **and** POST all received form fields + `treq=1` to `{PaymentHost}/RMS/API/chkstat/returnipn.php` |
| **Return URL** | *(absent)* | Buyer browser redirected via **HTTP `POST`** after completing Hosted CC / redirect flow | Backend receives `POST`, verifies `skey`, POSTs all received fields + `treq=1` to `{PaymentHost}/RMS/API/chkstat/returnipn.php`, then redirects browser via **HTTP `303 See Other` (`GET`)** to frontend SPA |

### Inbound Verification Formula (`skey`)
Verify **both** `domain === credentials.merchantId` and two-step MD5 `skey` using `secretKey`:
```text
key0 = md5( "{tranID}{orderid}{status}{domain}{amount}{currency}" )
key1 = md5( "{paydate}{domain}{key0}{appcode}{secretKey}" )
valid = (domain === merchantId) && hash_equals(strtolower(key1), strtolower(skey))
```
- Inbound fields: `amount` (2 decimals), `orderid` (`vendor_order_id`), `tranID` (10–20 digit Fiuu ID), `domain` (`merchantId`), `status` (2-digit code), `appcode` (may be `""`), `error_code`, `error_desc`, `skey`, `currency`, `channel`, `paydate` (`YYYY-MM-DD HH:mm:ss`), optional `nbcb`, optional JSON string `extraP`.

### Inbound Status & Error Mapping
- `status === "00"` → **`PAID`** (Authorized/Captured/Settled)
- `status === "22"` → **`PENDING`** (awaiting authorization/payment)
- `status === "11"` + `error_code === "33"` → **`EXPIRED`** (payment window expired)
- `status === "11"` + `error_code === "36"` → **`CANCELLED`** (voided via `VoidPendingNonCash`)
- `status === "11"` (all other `error_code` values) → **`FAILED`**

---

## 5. Status Requery (`q_by_tid` & `q_by_oid`)

Prefer Indirect Status Requery on the **API Host** (`gate-query` only works `< 24h`, requires `txID`, and rate-limits at 1 req/5s):

| Case | Endpoint | Key Field | Rate Limit / Retention | Request `skey` Formula | Response `VrfKey` Formula |
|---|---|---|---|---|---|
| `txID` (`vendorReferenceId`) is known & numeric | `POST {ApiHost}/RMS/q_by_tid.php` | `txID` | 30 req/s · 180 days | `md5("{txID}{domain}{verifyKey}{amount}")` | `md5("{Amount}{secretKey}{Domain}{TranID}{StatCode}")` |
| `txID` is `null` (e.g. pending Hosted CC) | `POST {ApiHost}/RMS/query/q_by_oid.php` | `oID` (`<= 32` chars) | 10 req/s · 7 days | `md5("{oID}{domain}{verifyKey}{amount}")` | `md5("{Amount}{secretKey}{Domain}{OrderID}{StatCode}")` |

### Request & Response Rules
- **Request fields**: `domain` (`merchantId` — **not** `merchantID`), `txID` or `oID` (placed **first** in `skey`!), `amount` (2 decimals), `skey`, and **`type = 2`**.
- **Output format**: `type = 0` (the default if `type` is omitted) returns newline-delimited plain text (`StatCode: 00\nStatName: captured...` or `StatCode=00`). Always pass `type = 2` for JSON and keep a `Key: Value` / `Key=Value` line parser fallback.
- **Record-not-found (`Q203` / `Q303` / `Q00005`)**: Returned when a Hosted CC buyer has not submitted the card form yet. Map to **`PENDING`** (not `502`).
- **Other PSQ error codes** (`Q01`/`Q00001` missing param, `Q02` invalid param, `Q03`/`Q00007` system busy, `Q04`/`Q00003` merchant not found, `Q99` rate-blocked, `Q102`/`Q202`/`Q00004` invalid `skey`, `Q204` wrong amount) or **`VrfKey` mismatch**: Raise `BusinessException` (`502`/`503`).
- **`StatCode` / `StatName` mapping**:
  - `StatCode === "00"` or `StatName` in `captured`, `settled`, `authorized` → **`PAID`**
  - `StatName` in `cancelled`, `canceled`, `reqcancel` → **`CANCELLED`**
  - `StatName === "expired"` → **`EXPIRED`**
  - `StatCode === "11"` or `StatName` in `failed`, `blocked`, `reject/hold`, `release`, `chargeback`, `reqchargeback` → **`FAILED`**
  - `StatCode === "22"` or `StatName` in `pending`, `unknown` → **`PENDING`**

---

## 6. Pending Cancellation (`VoidPendingCash` & `VoidPendingNonCash`)

Both endpoints live on the **API Host**, use **`verifyKey`** (not `secretKey`), return JSON with `StatCode === "00"` on success, and must run **best-effort without throwing**:

### A. OTC Cash Channels (`OTC_ALFAMART`, `OTC_INDOMARET`)
- **Endpoint**: `POST {ApiHost}/RMS/API/VoidPendingCash/index.php`
- **Fields**: `tranID` (Fiuu PG transaction ID, **not** `txnID`), `amount` (2 decimals), `merchantID`, `checksum`
- **Formula**:
  ```text
  checksum = md5( "{tranID}{amount}{merchantID}{verifyKey}" )
  ```

### B. Direct Server Non-Cash Channels (`VA`, `QRIS`, `EWALLET`, `IB`, `BNPL`)
- **Endpoint**: `POST {ApiHost}/RMS/API/VoidPendingNonCash/index.php`
- **Fields**: `ReferenceNo` (`vendor_order_id`, `<= 32` chars), `TxnChannel` (Fiuu Direct Server channel code, e.g. `E2PAY_BCA_VA`), `TxnAmount` (2 decimals), `MerchantID`, `Signature`
- **Formula**:
  ```text
  Signature = hash_hmac( "sha256", "{ReferenceNo}{TxnAmount}{MerchantID}", verifyKey )
  ```

### C. Hosted `CREDIT_CARD` (`credit`)
- Not eligible for `VoidPendingCash` or `VoidPendingNonCash` (`supports_cancel = false`); abandoned hosted sessions expire automatically via `PaymentExpirationTime`.

*(Post-payment voids/refunds on captured transactions use `/RMS/API/refundAPI/refund.php` or `/RMS/API/refundAPI/index.php` with `secretKey` — out of scope for pending attempt switching.)*

---

## 7. Canonical SIG Pay → Fiuu Indonesia Channel Map

| SIG Pay `PaymentMethod` | SIG Pay `PaymentChannel` | Fiuu `vendor_channel_code` | Integration | Min IDR | Cancel API |
|---|---|---|---|---|---|
| `VA` | `VA_BCA` | `E2PAY_BCA_VA` | Direct Server | `10000` | `VoidPendingNonCash` |
| `VA` | `VA_MANDIRI` | `E2PAY_MANDIRI_VA` | Direct Server | `10000` | `VoidPendingNonCash` |
| `VA` | `VA_BRI` | `E2PAY_BRI_VA` | Direct Server | `10000` | `VoidPendingNonCash` |
| `VA` | `VA_BNI` | `E2PAY_BNI_VA` | Direct Server | `10000` | `VoidPendingNonCash` |
| `VA` | `VA_PERMATA` | `E2PAY_PERMATA_VA` | Direct Server | `10000` | `VoidPendingNonCash` |
| `VA` | `VA_CIMB` | `E2PAY_CIMB_VA` | Direct Server | `10000` | `VoidPendingNonCash` |
| `VA` | `VA_BSI` | `E2PAY_BSI_VA` | Direct Server | `10000` | `VoidPendingNonCash` |
| `QRIS` | `QRIS` | `E2PAY_CIMB_QRIS` | Direct Server | `10000` | `VoidPendingNonCash` |
| `EWALLET` | `EWALLET_OVO` | `E2PAY_OVO` | Direct Server | `1000` | `VoidPendingNonCash` |
| `EWALLET` | `EWALLET_GOPAY` | `E2PAY_GOPAY` | Direct Server | `10000` | `VoidPendingNonCash` |
| `EWALLET` | `EWALLET_DANA` | `E2PAY_DANA` | Direct Server | `1000` | `VoidPendingNonCash` |
| `EWALLET` | `EWALLET_SHOPEEPAY` | `E2PAY_SHOPEEPAY_JUMPAPP` | Direct Server | `1000` | `VoidPendingNonCash` |
| `EWALLET` | `EWALLET_LINKAJA` | `E2PAY_LINKAJA_WCO` | Direct Server | `1000` | `VoidPendingNonCash` |
| `OTC` | `OTC_ALFAMART` | `E2PAY_ALFAMART` | Direct Server | `10000` | `VoidPendingCash` |
| `OTC` | `OTC_INDOMARET` | `E2PAY_INDOMARET` | Direct Server | `10000` | `VoidPendingCash` |
| `CARD` | `CREDIT_CARD` | `credit` *(default inactive)* | Hosted Page | `10000` | Unsupported (`PaymentExpirationTime`) |
| `IB` | `IB_CIMB_OCTO` | `E2PAY_CIMBOCTOCLICKS_IB` | Direct Server | `10000` | `VoidPendingNonCash` |
| `IB` | `IB_DANAMON` | `E2PAY_DBANKPRO_IB` | Direct Server | `10000` | `VoidPendingNonCash` |
| `BNPL` | `BNPL_KREDIVO` | `E2PAY_KREDIVO_FN` | Direct Server | `10000` | `VoidPendingNonCash` |
| `BNPL` | `BNPL_INDODANA` | `E2PAY_INDODANA_FN` | Direct Server | `10000` | `VoidPendingNonCash` |
