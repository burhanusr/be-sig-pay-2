# API Contract (v1) — `be-sig-pay-2`

Base prefix: `/api/v1`  
Format: JSON (`Content-Type: application/json`, `Accept: application/json`), strict `camelCase` untuk seluruh endpoint SIG Pay *(kecuali endpoint inbound dari payment gateway pihak ketiga)*. Seluruh `id` menggunakan UUID.

Dokumen terkait: [PRD.md](./PRD.md) · [GLOSSARY.md](./GLOSSARY.md) · [CODE_STYLE.md](./CODE_STYLE.md) · [ARCHITECTURE.md](./ARCHITECTURE.md) · [Postman Collection](../sig-pay.postman_collection.json)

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
Mengikuti format flat `LengthAwarePaginator` Laravel melalui `response()->success(SomeResource::collection($paginator), ...)` (jangan memanggil `->response()->getData(true)`):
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
  "timestamp": "2026-12-09T12:00:00Z",
  "requestId": "9f1a...",
  "validationErrors": [
    { "field": "amount", "message": "The amount field must be at least 1000." }
  ]
}
```
`errorCode` menggunakan `SCREAMING_SNAKE_CASE` (`VALIDATION_ERROR`, `UNAUTHENTICATED`, `FORBIDDEN`, `NOT_FOUND`, `METHOD_NOT_ALLOWED`, `DUPLICATE_RESOURCE`, `RESOURCE_IN_USE`, `TOO_MANY_REQUESTS`, `HTTP_ERROR`, `INTERNAL_SERVER_ERROR`, atau kode domain dari `BusinessException` dengan fallback `BUSINESS_ERROR`).

---

## 2. S2S Tenant API (Server-to-Server)

Digunakan oleh backend aplikasi internal (**Tenant**, mis. SIG Connect). SIG Pay hanya menyediakan alur **Hosted Payment Page** untuk aplikasi internal.

### Autentikasi HMAC-SHA256
Setiap request WAJIB menyertakan:
- `X-Api-Key`: `sig_*` (netral environment; mengikuti `tenant.environment` aktif saat `Payment` dibuat).
- `X-Timestamp`: Unix timestamp (detik), toleransi maksimal ±300 detik.
- `X-Signature`: `hash_hmac('sha256', "{METHOD}\n{PATH}\n{TIMESTAMP}\n{SHA256(rawBody)}", $secretKey)`
  - `{PATH}` contoh: `/api/v1/payments` (tanpa domain & query string).
  - Untuk `GET` tanpa body, `SHA256("")` = `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`.
- Error autentikasi: `401` (`MISSING_AUTH_HEADERS`, `INVALID_TIMESTAMP`, `TIMESTAMP_EXPIRED`, `INVALID_TENANT_CREDENTIALS`), `403` (`TENANT_INACTIVE`, dicek setelah signature valid).

### 2.1 Create Payment (`POST /api/v1/payments`)
- **Extra Header:** `X-Idempotency-Key` *(wajib, maks 128 karakter)*.
  - Key sama + payload identik → HTTP `200 OK` mengembalikan `Payment` yang sudah ada.
  - Key sama + payload berbeda → HTTP `409 Conflict` (`IDEMPOTENCY_CONFLICT`).
- **Aturan `redirectUrl`:** Opsional pada payload jika `Tenant.redirect_url` sudah terisi; jika keduanya kosong ditolak `422`.
- **Snapshot:** Menyimpan `tenant.environment` dan `tenant.payment_gateway_id` saat pembuatan. Menolak `422`/`503` bila `PaymentGateway` tidak aktif atau kredensial environment-nya belum dikonfigurasi di `.env`.

**Request Body:**
```json
{
  "externalOrderId": "INV-SIGC-2026-0001",
  "amount": 500000,
  "currency": "IDR",
  "description": "Pembayaran Uji Lab #0001",
  "redirectUrl": "https://connect.siglab.co.id/orders/INV-SIGC-2026-0001/result",
  "customer": {
    "name": "Budi Santoso",
    "email": "budi@example.com",
    "phone": "081298765432"
  },
  "metadata": {
    "invoiceNo": "INV-SIGC-2026-0001"
  }
}
```
*(Wajib: `externalOrderId`, `amount`, `customer.name`, `customer.email`, `customer.phone` [8–14 digit numerik non-sekuensial]. Opsional: `currency` default `"IDR"`, `description`, `redirectUrl`, `metadata`.)*

**Response (`201 Created` / `200 OK` jika idempotent):**
```json
{
  "success": true,
  "message": "Payment created successfully.",
  "data": {
    "id": "0195...",
    "referenceId": "PAY-01JQ...",
    "externalOrderId": "INV-SIGC-2026-0001",
    "environment": "sandbox",
    "gatewayCode": "e2pay",
    "amount": 500000,
    "currency": "IDR",
    "description": "Pembayaran Uji Lab #0001",
    "status": "PENDING",
    "anomalyFlag": null,
    "checkoutToken": "64-char-random-token",
    "checkoutUrl": "https://pay.siglab.co.id/checkout/64-char-random-token",
    "redirectUrl": "https://connect.siglab.co.id/orders/INV-SIGC-2026-0001/result",
    "expiresAt": "2026-12-09T12:00:00Z",
    "paidAt": null,
    "activeAttempt": null
  }
}
```

### 2.2 Get Payment Status (`GET /api/v1/payments/{referenceId}`)
Mengembalikan detail `Payment` milik `Tenant` terautentikasi beserta `activeAttempt` terakhir.

### 2.3 Cancel Payment (`POST /api/v1/payments/{referenceId}/cancel`)
Membatalkan `Payment` berstatus `PENDING` (menjalankan *best-effort cancel* ke gateway pada `activeAttempt` bila ada, menandai `CANCELLED`, memicu outbound webhook `payment.cancelled`). Menolak `409 Conflict` jika sudah terminal.

---

## 3. Outbound Webhook Contract (SIG Pay -> Tenant `webhook_url`)

Dikirim oleh modul `Webhook` ke `tenant.webhook_url` saat status `Payment` berubah.

**Headers:**
- `X-Webhook-Event`: `payment.paid` | `payment.expired` | `payment.cancelled` | `payment.failed`
- `X-Webhook-Timestamp`: Unix timestamp (detik)
- `X-Webhook-Signature`: `hash_hmac('sha256', "{timestamp}.{rawJsonBody}", $tenantSecretKey)`

**Body:**
```json
{
  "event": "payment.paid",
  "referenceId": "PAY-01JQ...",
  "externalOrderId": "INV-SIGC-2026-0001",
  "environment": "sandbox",
  "gatewayCode": "e2pay",
  "amount": 500000,
  "currency": "IDR",
  "status": "PAID",
  "channelCode": "E2PAY_BCA_VA",
  "paidAt": "2026-12-09T12:15:30Z",
  "timestamp": "2026-12-09T12:15:31Z"
}
```
**Ekspektasi Tenant:** Balas HTTP `2xx` dalam < 10 detik. Retry otomatis hingga 5x (backoff 1m, 5m, 30m, 2j, 6j) pada record `WebhookDelivery` yang sama.

---

## 4. Public Hosted Checkout API

Rate-limited (`throttle:60,1`), tanpa Bearer token, menggunakan capability `checkoutToken`.

| Method | Endpoint | Deskripsi |
|---|---|---|
| `GET` | `/api/v1/checkout/{checkoutToken}` | Detail tagihan (`referenceId`, `externalOrderId`, `tenantName`, `environment`, `amount`, `currency`, `description`, `status`, `expiresAt`, `redirectUrl`, `paidAt`), `activeAttempt` (dengan `instruction`), dan `availableChannels` dikelompokkan berdasarkan `category` (`VA`, `QRIS`, `EWALLET`, `OTC`, `CARD`, `IB`, `BNPL`) dari `PaymentChannel` aktif milik `Payment.paymentGateway` yang memenuhi batas `minAmount`/`maxAmount`. Juga digunakan untuk polling status pada channel inline (VA/QRIS/OTC) sebelum frontend mengarahkan ke `redirectUrl`. |
| `POST` | `/api/v1/checkout/{checkoutToken}/attempts` | Memilih atau mengganti `PaymentChannel` saat `Payment` masih `PENDING`. Payload: `{ "channelCode": "E2PAY_BCA_VA" }`. Menjalankan best-effort cancel pada attempt `PENDING` sebelumnya, lalu membuat `PaymentAttempt` baru. Mengembalikan `instruction` terstandar (`type`: `VA_NUMBER` \| `QR_STRING` \| `PAYMENT_CODE` \| `REDIRECT_URL` \| `FORM_POST`, `payload`). Khusus `CREDIT_CARD` selalu `FORM_POST`/`REDIRECT_URL` (zero PAN/CVV). |

---

## 5. Inbound Payment Gateway API

| Method | Endpoint | Deskripsi |
|---|---|---|
| `POST` | `/api/v1/gateways/{gatewayCode}/webhook` | Menerima S2S notify/callback dari payment gateway (mis. `e2pay`). Mencatat audit log di `gateway_webhooks`, memverifikasi kecocokan `{gatewayCode}`, signature (`skey` + `domain`), nominal, & mata uang, lalu memperbarui `PaymentAttempt` & `Payment` dan mengembalikan ACK spesifik protokol gateway (`CBTOKEN:MPSTATOK` untuk E2Pay `nbcb=1`, atau `200 OK` + POST `treq=1` untuk `nbcb=2`). |
| `GET` / `POST` | `/api/v1/gateways/{gatewayCode}/redirect` | Menerima browser redirect (`POST` atau `GET`) dari halaman payment gateway (mis. E2Pay Hosted CC / E-Wallet redirect), memverifikasi signature & mengirim ACK (`treq=1` bila diperlukan), lalu mengarahkan browser via HTTP `303 See Other` (`GET`) ke `redirect_url` milik `Tenant` (`?referenceId=...&externalOrderId=...&status=...`) bila `Payment` sudah `PAID`/terminal, atau kembali ke Hosted Payment Page SIG Pay bila `Payment` masih `PENDING`. |

---

## 6. Admin Portal Auth & Management API

### 6.1 Auth (`/api/v1/auth/*`)
| Method | Endpoint | Auth | Deskripsi |
|---|---|---|---|
| `GET` | `/api/v1/auth/captcha` | Public (`throttle:30,1`) | Single-use SVG CAPTCHA berlaku 3 menit (`captchaId`, `imageDataUri`, `expiresInSeconds`). |
| `GET` | `/api/v1/auth/sso-status` | Public | Status kesiapan SSO internal (`activeProvider`, `ssoEnabled`, `ssoLoginUrl`). |
| `POST` | `/api/v1/auth/login` | Public (`throttle:10,1`) | Login `{ email, password, captchaId, captchaCode }`, lockout 5x gagal → 5 menit, Sanctum Bearer token 8 jam (`accessToken`, `tokenType`, `expiresIn`, `user` + `permissions[]`). |
| `GET` | `/api/v1/auth/me` | `auth:sanctum` | Profil admin aktif & daftar permission. |
| `POST` | `/api/v1/auth/logout` | `auth:sanctum` | Revoke current Sanctum access token. |

### 6.2 Admin Resources (`/api/v1/admin/*`, semua `auth:sanctum` + `can:<permission>`)

Seluruh endpoint `GET` koleksi mendukung query pagination standar (`page`, `perPage`, `search`, `sortField`, `sortDirection`).

| Modul | Method | Endpoint | Permission | Catatan |
|---|---|---|---|---|
| **Gateway** | `GET` | `/api/v1/admin/gateways` | `gateways.view` | Daftar `PaymentGateway` server-managed (`id`, `code`, `driver`, `name`, `isActive`, `configuredEnvironments`, `channelsCount`; tanpa kredensial). Filter: `isActive`, `driver`, `search`. |
| **Gateway** | `GET` | `/api/v1/admin/gateways/{id}` | `gateways.view` | Detail `PaymentGateway` beserta daftar `channels` dan `configuredEnvironments`. |
| **Gateway** | `PUT` | `/api/v1/admin/gateways/{id}/status` | `gateways.manage` | Toggle operasional `{ "isActive": true \| false }`. |
| **Gateway** | `GET` | `/api/v1/admin/payment-channels` | `gateways.view` | Daftar `PaymentChannel` (filter `paymentGatewayId`, `category`, `isActive`, `search`). |
| **Gateway** | `PUT` | `/api/v1/admin/payment-channels/{id}/status` | `gateways.manage` | Toggle operasional `{ "isActive": true \| false }`. |
| **Tenant** | `GET` | `/api/v1/admin/tenants` | `tenants.view` | Filter `environment`, `paymentGatewayId`, `isActive`, `search` (`name`/`appId`). Tanpa `secretKey`. |
| **Tenant** | `POST` | `/api/v1/admin/tenants` | `tenants.manage` | Wajib `name`, `appId` (unique, immutable), `environment` (`sandbox`\|`production`), `paymentGatewayId` (aktif & kredensial `.env` untuk `environment` terisi, jika tidak → `422`). Opsional `webhookUrl`, `redirectUrl`, `isActive`. Mengembalikan `apiKey` (`sig_*`) & `secretKey` **hanya sekali**. |
| **Tenant** | `GET` | `/api/v1/admin/tenants/{id}` | `tenants.view` | Detail `Tenant` + `paymentGateway`, tanpa `secretKey`. |
| **Tenant** | `PUT` | `/api/v1/admin/tenants/{id}` | `tenants.manage` | Partial update `name`, `environment` (mutable), `paymentGatewayId` (mutable), `webhookUrl`, `redirectUrl` (`appId` immutable; `isActive` eksklusif di `/{id}/status`; memvalidasi kesiapan kredensial `.env` & status aktif gateway saat `environment` atau `paymentGatewayId` berubah). |
| **Tenant** | `PUT` | `/api/v1/admin/tenants/{id}/status` | `tenants.manage` | Payload `{ "isActive": true \| false }`. |
| **Tenant** | `POST` | `/api/v1/admin/tenants/{id}/rotate-keys` | `tenants.manage` | Immediate revocation atomik, mengembalikan `{ id, appId, environment, apiKey, secretKey, rotatedAt }` **hanya sekali**. |
| **Payment** | `GET` | `/api/v1/admin/payments` | `payments.view` | Filter: `tenantId`, `paymentGatewayId`, `environment`, `status`, `anomalyFlag`, `search` (`referenceId`/`externalOrderId`). |
| **Payment** | `GET` | `/api/v1/admin/payments/{id}` | `payments.view` | Detail `Payment` beserta `attempts` & `webhookDeliveries`. |
| **Payment** | `POST` | `/api/v1/admin/payments/demo` | `payments.create_demo` | Membuat `Payment` uji coba untuk `Tenant` ber-environment `sandbox` dan mengembalikan `checkoutUrl` asli untuk testing E2Pay Sandbox. |
| **Payment** | `POST` | `/api/v1/admin/payments/{id}/sync` | `payments.reconcile` | Rekonsiliasi / cek status manual ke API gateway untuk attempt aktif. |
| **Payment** | `GET` | `/api/v1/admin/gateway-webhooks` | `payments.view` | Audit log webhook masuk dari payment gateway (filter `gatewayCode`, `processingStatus`). |
| **Webhook** | `GET` | `/api/v1/admin/webhook-deliveries` | `webhooks.view` | Filter: `tenantId`, `status`, `paymentId`. |
| **Webhook** | `POST` | `/api/v1/admin/webhook-deliveries/{id}/retry` | `webhooks.retry` | Antrekan ulang pengiriman pada record `WebhookDelivery` yang sama. |

### 6.3 Role Matrix (`Auth`)
- **`super_admin`**: Semua permission (`gateways.view`, `gateways.manage`, `tenants.view`, `tenants.manage`, `payments.view`, `payments.create_demo`, `payments.reconcile`, `webhooks.view`, `webhooks.retry`).
- **`operator`**: `gateways.view`, `tenants.view`, `payments.view`, `payments.create_demo`, `payments.reconcile`, `webhooks.view`, `webhooks.retry`.
- **`viewer`**: `gateways.view`, `tenants.view`, `payments.view`, `webhooks.view`.
