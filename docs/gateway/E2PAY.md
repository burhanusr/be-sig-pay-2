# E2Pay Protocol Reference (SIG Pay Scope)

Authoritative protocol reference for SIG Pay's two active E2Pay integration modes:
- **Direct Server 1.4.0** — all non-card Indonesia channels (`VA`, `QRIS`, `EWALLET`, `OTC`, `IB`, `BNPL`).
- **Hosted Payment Page** — `CREDIT_CARD` (`channel = credit`, browser `FORM_POST`, zero PAN/CVV on SIG Pay).

> **Parameter-casing alert:** E2Pay uses different parameter names for the same concept across endpoints (`MerchantID` vs `merchant_id` vs `merchantID` vs `domain`; `ReferenceNo` vs `orderid` vs `oID`; `TxnID` vs `tranID` vs `txID` vs `TranID`; `Signature` vs `vcode` vs `skey` vs `checksum` vs `VrfKey`). Match the exact casing in each section below.

---

## 1. Hosts, Credentials, & Cross-Cutting Rules

### Two Separate Hosts
E2Pay splits payment-flow endpoints from merchant query/void APIs onto distinct hosts:

| Host Role | Production | Sandbox | Endpoints Served |
|---|---|---|---|
| **Payment Host** | `https://pay.fiuu.com` | `https://sandbox-payment.fiuu.com` | Direct Server (`/RMS/API/Direct/1.4.0/index.php`), Hosted Pay (`/RMS/pay/{MerchantID}/`), IPN ACK (`/RMS/API/chkstat/returnipn.php`), Channel Status (`/RMS/API/chkstat/channel_status.php`) |
| **API Host** | `https://api.fiuu.com` | `https://sandbox-api.fiuu.com` | Requery (`/RMS/q_by_tid.php`, `/RMS/query/q_by_oid.php`, `/RMS/API/gate-query/index.php`), Void (`/RMS/API/VoidPendingCash/index.php`, `/RMS/API/VoidPendingNonCash/index.php`) |

Default base URLs and paths live once per environment (`sandbox` / `production`) in `Modules/Gateway/config/config.php` (optional per-gateway overrides via `E2PAY_{SANDBOX|PRODUCTION}_{PAYMENT|API}_BASE_URL`).

### Credentials (Server-Side `.env` → `Modules/Gateway/config/config.php`, [ADR 0001](../adr/0001-server-managed-payment-gateways.md))
All E2Pay secrets live exclusively in server `.env` variables mapped by `PaymentGateway.code` and environment (`gateway.gateways.{code}.{sandbox|production}`) in `Modules/Gateway/config/config.php` — never stored in DB or exposed via HTTP. Each `PaymentGateway` represents one merchant account covering both environments; the runtime `Environment` comes from `Payment.environment` and is passed explicitly into adapter methods. Adding another E2Pay merchant account in `.env` + config (`driver: e2pay`) registers another `PaymentGateway`.
- **`merchantId`** *(mandatory, `E2PAY_{SANDBOX|PRODUCTION}_MERCHANT_ID`)*: E2Pay Merchant ID (`SB_*` in sandbox). Passed as `MerchantID`, `merchant_id`, `merchantID`, or `domain` depending on endpoint.
- **`verifyKey`** *(mandatory, `E2PAY_{SANDBOX|PRODUCTION}_VERIFY_KEY`)*: Outbound request signing key (`Signature`, `vcode`, requery `skey`, void `checksum` / `Signature`).
- **`secretKey`** *(mandatory, `E2PAY_{SANDBOX|PRODUCTION}_SECRET_KEY`)*: Inbound verification key (webhook/redirect `skey` and requery `VrfKey`).
- **`extendedVcode`** *(optional boolean, default `false`, `E2PAY_{SANDBOX|PRODUCTION}_EXTENDED_VCODE`)*: Appends `{currency}` to Hosted Payment Page `vcode` when *"Use extended format for Verify Payment"* is enabled in E2Pay Merchant Portal.
- **`paymentBaseUrl` / `apiBaseUrl`** *(optional URLs, `E2PAY_{SANDBOX|PRODUCTION}_{PAYMENT|API}_BASE_URL`)*: Optional host overrides (defaulting to the Payment/API Host constants above).

### Shared Formatting & Invariants
- **Amount format**: Always 2 decimal places with `.` and no thousands separator (`number_format($amount, 2, '.', '')`, e.g. `"500000.00"`), even for `IDR`.
- **Order ID length (`<= 32` chars)**: `q_by_oid.php` (`oID`) and `VoidPendingNonCash` (`ReferenceNo`) enforce **max 32 alphanumeric/dash chars**. Keep `gateway_order_id` (`ATT-{ULID}`, 30 chars) at or under 32 chars.
- **Buyer phone (`P04` fraud filter)**: Pass 8–14 numeric digits from a real customer phone number. E2Pay error `P04` blocks sequential dummy numbers such as `0123456789` / `081234567890`; reject missing/invalid phone numbers with `422` before calling E2Pay.
- **HTTP client header**: Send `application/x-www-form-urlencoded` with an explicit `User-Agent` (default: `curl`).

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
| `ReferenceNo` | M | `gateway_order_id` (`<= 32` chars) |
| `TxnType` | M | `"SALS"` (one-time sale/capture) |
| `TxnChannel` | M | Uppercase Direct Server channel code (`payment_channels.code`, e.g. `E2PAY_BCA_VA`, `E2PAY_CIMB_QRIS`) |
| `TxnCurrency` | M | `"IDR"` (ISO-417) |
| `TxnAmount` | M | 2-decimal string (`"150000.00"`) |
| `CustName` | M | Buyer full name |
| `CustEmail` | M | Valid buyer email |
| `CustContact` | M | Normalized numeric phone (8–14 digits, non-sequential) |
| `CustDesc` | M | Alphanumeric order description (avoid special chars blocked by E2Pay WAF) |
| `Signature` | M | Lowercase 32-char MD5 hex |
| `ReturnURL` | M | SIG Pay gateway redirect endpoint (`GET\|POST /api/v1/gateways/{gatewayCode}/redirect`) |
| `NotificationURL` | O | SIG Pay gateway webhook endpoint (`POST /api/v1/gateways/{gatewayCode}/webhook`) |
| `CallbackURL` | O | SIG Pay gateway webhook endpoint (`POST /api/v1/gateways/{gatewayCode}/webhook`) |

### Response Structure & Instruction Mapping
E2Pay returns JSON `{ MerchantID, ReferenceNo, TxnType, TxnID, TxnChannel, TxnCurrency, TxnAmount, TxnData }` where `TxnData` holds `{ RequestURL, RequestMethod, RequestType, RequestData }`:
- **`RequestType` values**: `RESPONSE` (final inline instruction: VA, QRIS, OTC), `REDIRECT`, or `POPUP` (E-Wallets, IB, BNPL).
- **Instruction extraction order**:
  1. `TxnData.RequestData.VirtualAccountAssigned` (or `va_number`) → `VA_NUMBER`
  2. `TxnData.RequestData.QRCode` (or `qr_string`) → `QR_STRING`
  3. `TxnData.RequestData.PaymentCode` → `PAYMENT_CODE`
  4. `TxnData.RequestMethod === "POST"` with non-empty `TxnData.RequestData` → **`FORM_POST`** (`actionUrl = RequestURL`, `method = "POST"`, `fields = RequestData`)
  5. Otherwise non-empty `TxnData.RequestURL` → `REDIRECT_URL`.
- **`ExpireDate`**: When `TxnData.RequestData.ExpireDate` is a 14-digit string (`YYYYMMDDHHmmss`), parse it; otherwise fall back to requested/channel expiry.
- **HTTP 200 application errors**: Detect `error_code` / `ErrorCode` / `status: false`, or empty `TxnID` without valid instruction data, and raise `502` `GATEWAY_REQUEST_FAILED` `BusinessException`.

---

## 3. Hosted Payment Page (`CREDIT_CARD` — Zero PAN/CVV)

- **Browser target**: `POST {PaymentHost}/RMS/pay/{MerchantID}/` (trailing slash `/` after `{MerchantID}` is mandatory for `POST`).
- **Server-side behavior**: No S2S HTTP call during `charge()`. SIG Pay returns `instructionType = "FORM_POST"` with `gatewayReferenceId = null` (E2Pay assigns `tranID` after buyer submits card form).
- **Hash formula (`vcode`)**:
  - Standard (`extendedVcode = false`): `md5( "{amount}{merchantId}{orderid}{verifyKey}" )`
  - Extended (`extendedVcode = true`): `md5( "{amount}{merchantId}{orderid}{verifyKey}{currency}" )`

### Form Fields (`instructionPayload.fields`)
| Field | M/O | Value / Rule |
|---|---|---|
| `merchant_id` | O | `credentials.merchantId` (also in URL path) |
| `amount` | M | 2-decimal string (`"150000.00"`) |
| `orderid` | M | `gateway_order_id` (`<= 32` chars) |
| `currency` | M | `"IDR"` |
| `channel` | O | `"credit"` |
| `bill_name` | M | Buyer full name (alphanumeric, max 128 chars) |
| `bill_email` | M | Valid buyer email (max 128 chars) |
| `bill_mobile` | M | Normalized numeric phone (8–14 digits, non-sequential) |
| `bill_desc` | M | Alphanumeric order description |
| `country` | O | `"ID"` |
| `vcode` | M | Lowercase 32-char MD5 hex |
| `returnurl` | O | SIG Pay gateway redirect endpoint (`/api/v1/gateways/{gatewayCode}/redirect`) |
| `callbackurl` | O | SIG Pay gateway webhook endpoint (`/api/v1/gateways/{gatewayCode}/webhook`) |
| `cancelurl` | O | SIG Pay gateway redirect endpoint (`/api/v1/gateways/{gatewayCode}/redirect?cancelled=1&orderid={gateway_order_id}`) |
| `PaymentExpirationTime` | O | ISO-8601 UTC timestamp (`YYYY-MM-DDTHH:mm:ssZ`) |

- **Iframe restriction**: Always navigate top-level or popup window (never embed 3DS in an `<iframe>`).

---

## 4. Inbound Endpoints, `skey` Verification, & IPN ACK

E2Pay delivers outcomes via `application/x-www-form-urlencoded` **HTTP `POST`** (raw values before hashing):

| E2Pay Trigger | `nbcb` Value | SIG Pay Endpoint | Required ACK |
|---|---|---|---|
| **Callback URL** | `"1"` | `POST /api/v1/gateways/{gatewayCode}/webhook` | Respond HTTP `200` `text/plain` exact body `CBTOKEN:MPSTATOK` |
| **Notification URL** | `"2"` | `POST /api/v1/gateways/{gatewayCode}/webhook` | Respond HTTP `200` (`OK`) **and** POST all received fields + `treq=1` to `{PaymentHost}/RMS/API/chkstat/returnipn.php` |
| **Return URL** | *(absent)* | `GET\|POST /api/v1/gateways/{gatewayCode}/redirect` | Verify `skey`, POST all received fields + `treq=1` to `returnipn.php`, then redirect browser `303 See Other` (`GET`) to Tenant `redirect_url` (if terminal/`PAID`) or SIG Pay Hosted Payment Page (if still `PENDING`) |

### Inbound Verification Formula (`skey`)
Verify **both** `domain === credentials.merchantId` and two-step MD5 `skey` using `secretKey`:
```text
key0 = md5( "{tranID}{orderid}{status}{domain}{amount}{currency}" )
key1 = md5( "{paydate}{domain}{key0}{appcode}{secretKey}" )
valid = (domain === merchantId) && hash_equals(strtolower(key1), strtolower(skey))
```

### Inbound Status & Error Mapping
- `status === "00"` → **`PAID`**
- `status === "22"` → **`PENDING`**
- `status === "11"` + `error_code === "33"` → **`EXPIRED`**
- `status === "11"` + `error_code === "36"` → **`CANCELLED`**
- `status === "11"` (all other `error_code`) → **`FAILED`**

---

## 5. Status Requery (`q_by_tid` & `q_by_oid`)

Use Indirect Status Requery on the **API Host**:

| Case | Endpoint | Key Field | Rate Limit / Retention | Request `skey` Formula | Response `VrfKey` Formula |
|---|---|---|---|---|---|
| `txID` (`gatewayReferenceId`) known & numeric | `POST {ApiHost}/RMS/q_by_tid.php` | `txID` | 30 req/s · 180 days | `md5("{txID}{domain}{verifyKey}{amount}")` | `md5("{Amount}{secretKey}{Domain}{TranID}{StatCode}")` |
| `txID` is `null` (e.g. pending Hosted CC) | `POST {ApiHost}/RMS/query/q_by_oid.php` | `oID` (`<= 32` chars) | 10 req/s · 7 days | `md5("{oID}{domain}{verifyKey}{amount}")` | `md5("{Amount}{secretKey}{Domain}{OrderID}{StatCode}")` |

- Always send `type = 2` (JSON) and keep a `Key: Value` / `Key=Value` line-parser fallback.
- Map `Q203` / `Q303` / `Q00005` (record not found yet for pending Hosted CC) to **`PENDING`**.
- Other PSQ errors or `VrfKey` mismatch → raise `BusinessException` (`502`/`503`).
- `StatCode` / `StatName` mapping: `"00"` / `captured`/`settled`/`authorized` → `PAID`; `cancelled`/`canceled`/`reqcancel` → `CANCELLED`; `expired` → `EXPIRED`; `"11"` / `failed`/`blocked`/`reject/hold`/`release`/`chargeback`/`reqchargeback` → `FAILED`; `"22"` / `pending`/`unknown` → `PENDING`.

---

## 6. Pending Cancellation (`VoidPendingCash` & `VoidPendingNonCash`)

Both live on **API Host**, use **`verifyKey`**, return JSON with `StatCode === "00"` on success, and run **best-effort without throwing**:

- **OTC Cash (`E2PAY_ALFAMART`, `E2PAY_INDOMARET`)**: `POST {ApiHost}/RMS/API/VoidPendingCash/index.php` with `tranID`, `amount` (2 decimals), `merchantID`, `checksum = md5("{tranID}{amount}{merchantID}{verifyKey}")`.
- **Direct Server Non-Cash (`VA`, `QRIS`, `EWALLET`, `IB`, `BNPL`)**: `POST {ApiHost}/RMS/API/VoidPendingNonCash/index.php` with `ReferenceNo` (`gateway_order_id`), `TxnChannel` (`payment_channels.code`), `TxnAmount` (2 decimals), `MerchantID`, `Signature = hash_hmac("sha256", "{ReferenceNo}{TxnAmount}{MerchantID}", verifyKey)`.
- **Hosted `CREDIT_CARD` (`credit`)**: `supports_cancel = false`; abandoned sessions expire via `PaymentExpirationTime`.

---

## 7. E2Pay Indonesia `PaymentChannel` Catalog (Owned Directly by `e2pay`)

| `category` | `code` | `name` | `icon` | Integration | Min IDR | `supports_cancel` |
|---|---|---|---|---|---|---|
| `VA` | `E2PAY_BCA_VA` | BCA Virtual Account | `bca` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `VA` | `E2PAY_MANDIRI_VA` | Mandiri Virtual Account | `mandiri` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `VA` | `E2PAY_BRI_VA` | BRI Virtual Account | `bri` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `VA` | `E2PAY_BNI_VA` | BNI Virtual Account | `bni` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `VA` | `E2PAY_PERMATA_VA` | Permata Virtual Account | `permata` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `VA` | `E2PAY_CIMB_VA` | CIMB Niaga Virtual Account | `cimb` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `VA` | `E2PAY_BSI_VA` | BSI Virtual Account | `bsi` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `QRIS` | `E2PAY_CIMB_QRIS` | QRIS | `qris` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `EWALLET` | `E2PAY_OVO` | OVO | `ovo` | Direct Server | `1000` | `true` (`VoidPendingNonCash`) |
| `EWALLET` | `E2PAY_GOPAY` | GoPay | `gopay` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `EWALLET` | `E2PAY_DANA` | DANA | `dana` | Direct Server | `1000` | `true` (`VoidPendingNonCash`) |
| `EWALLET` | `E2PAY_SHOPEEPAY_JUMPAPP` | ShopeePay | `shopeepay` | Direct Server | `1000` | `true` (`VoidPendingNonCash`) |
| `EWALLET` | `E2PAY_LINKAJA_WCO` | LinkAja | `linkaja` | Direct Server | `1000` | `true` (`VoidPendingNonCash`) |
| `OTC` | `E2PAY_ALFAMART` | Alfamart | `alfamart` | Direct Server | `10000` | `true` (`VoidPendingCash`) |
| `OTC` | `E2PAY_INDOMARET` | Indomaret | `indomaret` | Direct Server | `10000` | `true` (`VoidPendingCash`) |
| `CARD` | `credit` | Credit Card (Visa / Mastercard) | `credit-card` | Hosted Page | `10000` | `false` *(default inactive)* |
| `IB` | `E2PAY_CIMBOCTOCLICKS_IB` | CIMB OCTO Clicks | `cimb` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `IB` | `E2PAY_DBANKPRO_IB` | Danamon Online Banking | `danamon` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `BNPL` | `E2PAY_KREDIVO_FN` | Kredivo | `kredivo` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
| `BNPL` | `E2PAY_INDODANA_FN` | Indodana | `indodana` | Direct Server | `10000` | `true` (`VoidPendingNonCash`) |
