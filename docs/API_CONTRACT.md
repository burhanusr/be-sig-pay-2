# API Contract (v1) — `be-sig-pay-2`

Base prefix: `/api/v1`  
Format: JSON (`Content-Type: application/json`, `Accept: application/json`), strict `camelCase` untuk seluruh endpoint SIG Pay *(kecuali callback masuk dari vendor eksternal)*. Seluruh `id` menggunakan UUID.

Dokumen terkait: [PRD.md](./PRD.md) · [GLOSSARY.md](./GLOSSARY.md) · [CODE_STYLE.md](./CODE_STYLE.md) · [ARCHITECTURE.md](./ARCHITECTURE.md) · [Postman Collection](../sig-pay.postman_collection.json) *(diperbarui inkremental tiap modul selesai)*

---

## 1. Standard Response Envelopes

### Success Response (`response()->success(...)`)
Header selalu menyertakan `X-Request-Id`.
```json
{
  "success": true,
  "message": "Payment created successfully.",
  "data": {}
}
```

### Paginated List Response
Mengikuti `Resource::collection($paginator)->response()->getData(true)` di dalam `data`:
```json
{
  "success": true,
  "data": {
    "current_page": 1,
    "data": [],
    "first_page_url": "...",
    "from": 1,
    "last_page": 5,
    "per_page": 15,
    "to": 15,
    "total": 72
  }
}
```

### Error Response (`ApiExceptionHandler`)
```json
{
  "status": 422,
  "errorCode": "VALIDATION_ERROR",
  "message": "The given data was invalid.",
  "timestamp": "2026-12-06T12:00:00Z",
  "requestId": "9f1a...",
  "validationErrors": [
    { "field": "amount", "message": "The amount field must be at least 1000." }
  ]
}
```
Field opsional lain: `allowedMethods` (pada `405 Method Not Allowed`). `errorCode` menggunakan `SCREAMING_SNAKE_CASE` (`VALIDATION_ERROR`, `UNAUTHENTICATED`, `FORBIDDEN`, `NOT_FOUND`, `METHOD_NOT_ALLOWED`, `DUPLICATE_RESOURCE`, `RESOURCE_IN_USE`, `TOO_MANY_REQUESTS`, `HTTP_ERROR`, `INTERNAL_SERVER_ERROR`, atau kode domain dari `BusinessException` dengan fallback `BUSINESS_ERROR`).

---

## 2. S2S Tenant API (Server-to-Server)

Digunakan oleh backend aplikasi internal (**Tenant**).

### Autentikasi HMAC-SHA256
Setiap request WAJIB menyertakan header berikut:
- `X-Api-Key`: `pk_sbx_*` (mode Sandbox) atau `pk_live_*` (mode Production).
- `X-Timestamp`: Unix timestamp (detik), toleransi maksimal ±300 detik.
- `X-Signature`: `hash_hmac('sha256', "{METHOD}\n{PATH}\n{TIMESTAMP}\n{SHA256(rawBody)}", $secretKey)`
  - Contoh `{PATH}`: `/api/v1/payments` (tanpa domain & tanpa query string).
  - Untuk `GET` tanpa body, `SHA256("")` = `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`.
- Error autentikasi lewat `ApiExceptionHandler` (ADR 0003): `401` (`MISSING_AUTH_HEADERS`, `INVALID_TIMESTAMP`, `TIMESTAMP_EXPIRED`, `INVALID_TENANT_CREDENTIALS`), dan `403` (`TENANT_INACTIVE`, hanya dicek setelah signature valid).

### 2.1 Create Payment (`POST /api/v1/payments`)
- **Extra Header:** `X-Idempotency-Key` *(wajib, maks 128 karakter)*.
  - Key sama + payload identik -> HTTP `200 OK` mengembalikan `Payment` yang sudah ada.
  - Key sama + payload berbeda -> HTTP `409 Conflict`.
- **Mode:**
  - Kirim **tanpa** `paymentChannel` -> **Hosted Checkout** (customer memilih channel di `checkoutUrl`).
  - Kirim **dengan** `paymentChannel` -> **Direct API** (SIG Pay langsung membuat `PaymentAttempt` pertama dan membalas `activeAttempt.instruction`).
- **Catatan:** `expiresAt` ditentukan otomatis oleh SIG Pay agar sinkron dengan batas waktu vendor.

**Request Body:**
```json
{
  "externalOrderId": "INV-LIMS-2026-0001",
  "amount": 500000,
  "currency": "IDR",
  "paymentChannel": "VA_BCA",
  "redirectUrl": "https://lims.siglab.co.id/orders/INV-LIMS-2026-0001/done",
  "customer": {
    "name": "Budi Santoso",
    "email": "budi@example.com",
    "phone": "081234567890"
  },
  "metadata": {
    "customerTier": "platinum"
  }
}
```
*(Field `paymentChannel`, `currency` default `"IDR"`, `redirectUrl`, `customer.phone`, dan `metadata` bersifat opsional.)*

**Response (`201 Created` / `200 OK` jika idempotent):**
```json
{
  "success": true,
  "message": "Payment created successfully.",
  "data": {
    "id": "0195...",
    "referenceId": "PAY-01JQ...",
    "externalOrderId": "INV-LIMS-2026-0001",
    "environment": "sandbox",
    "amount": 500000,
    "currency": "IDR",
    "status": "PENDING",
    "anomalyFlag": null,
    "checkoutToken": "64-char-random-token",
    "checkoutUrl": "https://pay.siglab.co.id/checkout/64-char-random-token",
    "expiresAt": "2026-12-07T12:00:00Z",
    "paidAt": null,
    "activeAttempt": {
      "id": "0195...",
      "vendorOrderId": "ATT-01JQ...",
      "vendorCode": "e2pay_fiuu",
      "paymentChannel": "VA_BCA",
      "status": "PENDING",
      "instruction": {
        "type": "VA_NUMBER",
        "value": "8012345678901234",
        "form": null
      },
      "expiresAt": "2026-12-07T12:00:00Z"
    }
  }
}
```
*(`activeAttempt` bernilai `null` pada mode Hosted Checkout sebelum customer memilih metode bayar.)*

### 2.2 Get Payment Status (`GET /api/v1/payments/{referenceId}`)
Mengembalikan detail `Payment` (scoped ke `Tenant` & environment dari `X-Api-Key`) beserta `activeAttempt` terakhir.

### 2.3 Cancel Payment (`POST /api/v1/payments/{referenceId}/cancel`)
Membatalkan `Payment` yang masih berstatus `PENDING` (melakukan best-effort cancel ke vendor untuk `activeAttempt` jika ada, mengubah `Payment.status` menjadi `CANCELLED`, dan mengirim outbound webhook `payment.cancelled`). Menolak dengan HTTP `409 Conflict` jika `Payment` sudah terminal (`PAID`/`EXPIRED`/`CANCELLED`/`FAILED`).

---

## 3. Outbound Webhook Contract (SIG Pay -> Tenant)

Dikirim oleh modul `Webhook` ke `tenant.sandbox_webhook_url` atau `tenant.prod_webhook_url` (sesuai `Payment.environment`) saat status `Payment` berubah.

**Headers:**
- `X-Webhook-Event`: `payment.paid` | `payment.expired` | `payment.cancelled` | `payment.failed`
- `X-Webhook-Timestamp`: Unix timestamp (detik)
- `X-Webhook-Signature`: `hash_hmac('sha256', "{timestamp}.{rawJsonBody}", $tenantEnvSecretKey)` *(memakai `sandbox_secret_key` untuk `sandbox` atau `prod_secret_key` untuk `production` melalui `TenantService`)*

**Body:**
```json
{
  "event": "payment.paid",
  "referenceId": "PAY-01JQ...",
  "externalOrderId": "INV-LIMS-2026-0001",
  "environment": "production",
  "amount": 500000,
  "currency": "IDR",
  "status": "PAID",
  "paymentChannel": "QRIS",
  "paidAt": "2026-12-06T12:15:30Z",
  "timestamp": "2026-12-06T12:15:31Z"
}
```
**Ekspektasi Tenant:** Balas HTTP `2xx` dalam < 10 detik. Jika gagal, SIG Pay mengulang hingga 5x (backoff 1m, 5m, 30m, 2j, 6j) pada record `WebhookDelivery` yang sama.

---

## 4. Public Hosted Checkout API

Rate-limited (`throttle:60,1`), tanpa Bearer token, menggunakan capability `checkoutToken`.

| Method | Endpoint | Deskripsi |
|---|---|---|
| `GET` | `/api/v1/checkout/{checkoutToken}` | Detail tagihan (`tenantName`, `amount`, `status`, `expiresAt`, `redirectUrl`, `isSandbox`), `activeAttempt` saat ini, dan daftar `availablePaymentChannels` (dikelompokkan per `PaymentMethod`) yang aktif pada `VendorAccount` terpilih. |
| `POST` | `/api/v1/checkout/{checkoutToken}/attempts` | Memilih atau mengganti `paymentChannel` (tanpa batas jumlah ganti selama `PENDING`). Payload: `{ "paymentChannel": "QRIS" }`. Melakukan best-effort cancel pada attempt lama lalu membuat `PaymentAttempt` baru. Untuk `CREDIT_CARD`, mengembalikan `instruction.type = "REDIRECT_URL"` atau `"FORM_POST"` (dilarang mengirim PAN/CVV). |
| `POST` | `/api/v1/checkout/{checkoutToken}/simulate` | Khusus `environment = sandbox` dengan vendor `simulator`. Payload: `{ "status": "PAID" \| "FAILED" }` untuk simulasi penyelesaian pembayaran di sandbox (ditolak `403 SIMULATE_NOT_ALLOWED` untuk `production` maupun vendor nyata seperti `e2pay_fiuu`). |

---

## 5. Inbound Vendor Callback API

| Method | Endpoint | Deskripsi |
|---|---|---|
| `POST` | `/api/v1/callbacks/vendors/{vendorCode}` | Menerima callback/notifikasi S2S dari vendor (`e2pay_fiuu`, `simulator`, dan kelak `midtrans`, `xendit`). Seluruh raw callback dicatat di `vendor_callbacks`, lalu diverifikasi signature, identitas merchant (`domain`), kesesuaian `vendorCode`, dan kecocokan nominal/mata uang sebelum memperbarui `PaymentAttempt` & `Payment`. Format response ACK mengikuti protokol masing-masing vendor (mis. `CBTOKEN:MPSTATOK` pada Fiuu `nbcb=1` atau post-back `treq=1` ke `returnipn` pada Fiuu `nbcb=2`). |
| `POST` / `GET` | `/api/v1/callbacks/vendors/{vendorCode}/return` | Endpoint pendaratan browser (`ReturnURL`) setelah customer menyelesaikan pembayaran/3DS di halaman vendor (menangani vendor seperti Fiuu yang me-redirect browser via HTTP `POST`, menjalankan post-back `treq=1` bila diperlukan, lalu me-redirect browser dengan HTTP `303 See Other` `GET` ke halaman Hosted Checkout atau `redirectUrl` **Tenant**). |

---

## 6. Admin Portal Auth & Management API

### 6.1 Auth (`/api/v1/auth/*`)
| Method | Endpoint | Auth | Deskripsi |
|---|---|---|---|
| `GET` | `/api/v1/auth/captcha` | Public (`throttle:30,1`) | Menghasilkan single-use SVG CAPTCHA berlaku **3 menit** di Cache (`captchaId`, `imageDataUri`, `expiresInSeconds`), case-insensitive dan langsung hangus setelah sekali diverifikasi. |
| `GET` | `/api/v1/auth/sso-status` | Public | Status kesiapan SSO internal dari `config` (`activeProvider`, `ssoEnabled`, `ssoLoginUrl`). |
| `POST` | `/api/v1/auth/login` | Public (`throttle:10,1`) | Login `{ email, password, captchaId, captchaCode }`, lockout **5x gagal -> blokir 5 menit** per email+IP (`RateLimiter`), menerbitkan Sanctum Bearer token berlaku **8 jam** (`accessToken`, `tokenType`, `expiresIn`, `user` beserta `permissions[]`). |
| `GET` | `/api/v1/auth/me` | `auth:sanctum` | Profil admin aktif & daftar permission. |
| `POST` | `/api/v1/auth/logout` | `auth:sanctum` | Revoke current Sanctum access token. |

### 6.2 Admin Resources (`/api/v1/admin/*`, semua `auth:sanctum` + `can:<permission>`)

Seluruh endpoint `GET` koleksi mendukung query pagination standar (`page`, `perPage`, `search`, `sortField`, `sortDirection`) dan mengembalikan envelope pagination standar.

| Modul | Method | Endpoint | Permission | Catatan |
|---|---|---|---|---|
| **Tenant** | `GET` | `/api/v1/admin/tenants` | `tenants.view` | Filter `isActive`, `search` (`name`/`appId`), sort (`name`, `appId`, `createdAt`, `isActive`). Tanpa `secretKey`. |
| **Tenant** | `POST` | `/api/v1/admin/tenants` | `tenants.manage` | Wajib `name` & `appId` (slug unik, immutable); vendor account & URL per env opsional. Mengembalikan `sandboxSecretKey` & `prodSecretKey` **hanya sekali** saat dibuat. |
| **Tenant** | `GET` | `/api/v1/admin/tenants/{id}` | `tenants.view` | Detail tenant + eager-loaded `sandboxVendorAccount` & `prodVendorAccount`, tanpa `secretKey`. |
| **Tenant** | `PUT` | `/api/v1/admin/tenants/{id}` | `tenants.manage` | Partial update `name`, `sandboxVendorAccountId`, `prodVendorAccountId`, `sandboxWebhookUrl`, `prodWebhookUrl`, `sandboxDefaultRedirectUrl`, `prodDefaultRedirectUrl` (`appId` immutable; `isActive` eksklusif di `/{id}/status`). |
| **Tenant** | `PUT` | `/api/v1/admin/tenants/{id}/status` | `tenants.manage` | Payload `{ "isActive": true \| false }`. |
| **Tenant** | `POST` | `/api/v1/admin/tenants/{id}/rotate-keys` | `tenants.manage` | Payload `{ "environment": "sandbox" \| "production" }`; immediate revocation atomik, mengembalikan `{ id, appId, environment, apiKey, secretKey, rotatedAt }` sekali saja. |
| **Vendor** | `GET` | `/api/v1/admin/vendors` | `vendors.view` | Daftar master `Vendor` (`simulator`, `e2pay_fiuu`, dst.). |
| **Vendor** | `GET` | `/api/v1/admin/vendors/{id}` | `vendors.view` | Detail `Vendor` beserta ringkasan akun & `VendorChannel`. |
| **Vendor** | `PUT` | `/api/v1/admin/vendors/{id}/status` | `vendors.manage` | Global kill-switch `Vendor` (`{ "isActive": boolean }`). |
| **Vendor** | `GET` | `/api/v1/admin/vendor-accounts` | `vendors.view` | Daftar `VendorAccount` tanpa menampilkan nilai `credentials` (hanya `configuredCredentialKeys`). |
| **Vendor** | `POST` | `/api/v1/admin/vendor-accounts` | `vendors.manage` | Tambah `VendorAccount` (terenkripsi di DB; validasi kredensial ketat per vendor; `simulator` khusus `sandbox`). |
| **Vendor** | `GET` | `/api/v1/admin/vendor-accounts/{id}` | `vendors.view` | Detail `VendorAccount` tanpa nilai `credentials` (hanya `configuredCredentialKeys`). |
| **Vendor** | `PUT` | `/api/v1/admin/vendor-accounts/{id}` | `vendors.manage` | Update `name`, `credentials` (partial merge), & `isActive` (`vendorId` & `environment` immutable). |
| **Vendor** | `PUT` | `/api/v1/admin/vendor-accounts/{id}/status` | `vendors.manage` | Payload `{ "isActive": true \| false }`. |
| **Vendor** | `GET` | `/api/v1/admin/payment-methods` | `vendors.view` | Daftar grup `PaymentMethod` (`VA`, `QRIS`, `EWALLET`, dst.) terurut `sortOrder`. |
| **Vendor** | `PUT` | `/api/v1/admin/payment-methods/{id}` | `vendors.manage` | Update display `name` & `sortOrder` grup `PaymentMethod`. |
| **Vendor** | `PUT` | `/api/v1/admin/payment-methods/{id}/status` | `vendors.manage` | Aktif/nonaktifkan 1 grup `PaymentMethod` (`{ "isActive": boolean }`). |
| **Vendor** | `GET` | `/api/v1/admin/payment-channels` | `vendors.view` | Daftar katalog `PaymentChannel` (`VA_BCA`, `QRIS`, dst.) beserta mapping `VendorChannel`. |
| **Vendor** | `PUT` | `/api/v1/admin/payment-channels/{id}` | `vendors.manage` | Update display `name` & `sortOrder` `PaymentChannel`. |
| **Vendor** | `PUT` | `/api/v1/admin/payment-channels/{id}/status` | `vendors.manage` | Aktif/nonaktifkan `PaymentChannel` secara global (`{ "isActive": boolean }`). |
| **Vendor** | `GET` | `/api/v1/admin/vendor-channels` | `vendors.view` | Daftar pemetaan `VendorChannel` (filter `vendorId`, `paymentChannelId`, `isActive`). |
| **Vendor** | `PUT` | `/api/v1/admin/vendor-channels/{id}` | `vendors.manage` | Update `minAmount`, `maxAmount`, `defaultExpiryMinutes`, `supportsCancel`. |
| **Vendor** | `PUT` | `/api/v1/admin/vendor-channels/{id}/status` | `vendors.manage` | Aktif/nonaktifkan `VendorChannel` per vendor (`{ "isActive": boolean }`). |
| **Payment** | `GET` | `/api/v1/admin/payments` | `payments.view` | Filter: `tenantId`, `environment`, `status`, `anomalyFlag` (`DUPLICATE_PAYMENT` \| `LATE_PAYMENT`), `search` (`referenceId`/`externalOrderId`). |
| **Payment** | `GET` | `/api/v1/admin/payments/{id}` | `payments.view` | Detail `Payment` beserta daftar `attempts` & ringkasan `webhookDeliveries`. |
| **Payment** | `POST` | `/api/v1/admin/payments/demo` | `payments.create_demo` | Membuat payment uji coba di mode sandbox untuk testing checkout. |
| **Payment** | `POST` | `/api/v1/admin/payments/{id}/sync` | `payments.reconcile` | Rekonsiliasi / cek status manual ke API vendor untuk attempt aktif. |
| **Payment** | `GET` | `/api/v1/admin/vendor-callbacks` | `payments.view` | Audit log callback masuk dari vendor (filter `vendorCode`, `processingStatus`). |
| **Webhook** | `GET` | `/api/v1/admin/webhook-deliveries` | `webhooks.view` | Filter: `tenantId`, `status`, `paymentId`. |
| **Webhook** | `POST` | `/api/v1/admin/webhook-deliveries/{id}/retry` | `webhooks.retry` | Antrekan ulang pengiriman pada record `WebhookDelivery` yang sama. |

### 6.3 Role Matrix Awal (`Auth`)
- **`super_admin`**: Semua permission (`tenants.*`, `vendors.*`, `payments.*`, `webhooks.*`).
- **`operator`**: `tenants.view`, `vendors.view`, `payments.view`, `payments.create_demo`, `payments.reconcile`, `webhooks.view`, `webhooks.retry`.
- **`viewer`**: `tenants.view`, `vendors.view`, `payments.view`, `webhooks.view`.
