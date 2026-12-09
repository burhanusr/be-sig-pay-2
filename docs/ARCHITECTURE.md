# System Architecture — `be-sig-pay-2`

`be-sig-pay-2` adalah backend JSON REST API (Laravel 13 Modular Monolith via `nwidart/laravel-modules`) yang menghubungkan aplikasi internal PT Saraswanti Indo Genetech (**Tenant**) ke payment gateway pihak ketiga (**PaymentGateway**: E2Pay, siap untuk Midtrans/Xendit) melalui satu Hosted Payment Page terpusat (UI dirender oleh `fe-sig-pay-2`).

Dokumen terkait: [PRD.md](./PRD.md) · [GLOSSARY.md](./GLOSSARY.md) · [CODE_STYLE.md](./CODE_STYLE.md) · [API_CONTRACT.md](./API_CONTRACT.md) · [E2PAY.md](./gateway/E2PAY.md) · [ADRs](./adr/)

---

## 1. Peta Modul & Arah Ketergantungan

Lima modul di bawah `Modules/` dengan arah ketergantungan searah (tanpa circular dependency):

```mermaid
flowchart LR
    Auth["Auth<br/>Sanctum, RBAC, SVG CAPTCHA"]
    Gateway["Gateway<br/>PaymentGateway, PaymentChannel, Adapters"]
    Tenant["Tenant<br/>Internal Apps, S2S Keys, Gateway Binding"]
    Payment["Payment<br/>Payment, PaymentAttempt, Checkout, Gateway Inbound, Reconcile"]
    Webhook["Webhook<br/>Outbound WebhookDelivery & Retry Queue"]

    Tenant --> Gateway
    Payment --> Tenant
    Payment --> Gateway
    Payment -. "PaymentStatusChanged (Event)" .-> Webhook
    Webhook --> Tenant
```

### Tanggung Jawab Modul

| Modul | Tanggung Jawab Utama | Tabel Milik Modul |
|---|---|---|
| **`Auth`** | Autentikasi Admin Portal berbasis Sanctum, SVG CAPTCHA single-use, lockout login, RBAC (`super_admin`, `operator`, `viewer`), dan kolom kesiapan SSO internal. | `users`, `personal_access_tokens` |
| **`Gateway`** | Registry server-managed `PaymentGateway` (`code` + `driver`; kredensial `sandbox` & `production` eksklusif di `.env` → `Modules/Gateway/config/config.php`, [ADR 0001](./adr/0001-server-managed-payment-gateways.md)), daftar `PaymentChannel` milik masing-masing gateway beserta metadata UI standar ([ADR 0002](./adr/0002-gateway-owned-payment-channels.md)), Admin API read + toggle `is_active`, serta `PaymentGatewayAdapterInterface` (`E2PayAdapter`, siap untuk `Midtrans`, `Xendit`). | `payment_gateways`, `payment_channels` |
| **`Tenant`** | Registrasi aplikasi internal (1 record per aplikasi, unique `app_id`), konfigurasi `environment` (`sandbox`\|`production`) & `payment_gateway_id` yang dapat diubah dengan validasi kesiapan kredensial `.env` ([ADR 0004](./adr/0004-mutable-tenant-environment-with-payment-snapshots.md)), 1 pasang `api_key` netral-environment (`sig_*`) + `secret_key` terenkripsi, `webhook_url` & default `redirect_url`, middleware `tenant.signature`, dan helper penandatanganan outbound webhook. | `tenants` |
| **`Payment`** | Pembuatan `Payment` khusus Hosted Payment Page (S2S + idempotency + snapshot `environment` & `payment_gateway_id`), Public Hosted Checkout API (daftar channel aktif milik gateway snapshot + pilih/ganti channel dengan best-effort cancel, [ADR 0003](./adr/0003-separate-payment-and-payment-attempt.md)), inbound `GatewayWebhook` (`/api/v1/gateways/{code}/webhook`) & browser redirect proxy (`/api/v1/gateways/{code}/redirect`, [ADR 0005](./adr/0005-proxy-gateway-browser-redirects-through-backend.md)), auto-expiry, cancel oleh Tenant, rekonsiliasi status, deteksi anomali, dan admin demo payment. | `payments`, `payment_attempts`, `gateway_webhooks` |
| **`Webhook`** | Mendengar `PaymentStatusChanged` (`DB::afterCommit`), menandatangani payload HMAC-SHA256, mengirim ke `tenant.webhook_url` via Queue Worker dengan 5x exponential backoff pada 1 record `WebhookDelivery`, serta menyediakan log & retry manual di Admin. | `webhook_deliveries` |

---

## 2. Model Data Inti

Seluruh primary key memakai UUID (`HasUuids`) dan kolom memakai `snake_case`.

```mermaid
erDiagram
    payment_gateways ||--o{ payment_channels : "owns"
    payment_gateways ||--o{ tenants : "bound_to"
    payment_gateways ||--o{ payments : "snapshot_of"
    payment_gateways ||--o{ payment_attempts : "executes"
    payment_channels ||--o{ payment_attempts : "uses"
    tenants ||--o{ payments : "owns"
    payments ||--o{ payment_attempts : "has"
    payment_attempts ||--o{ gateway_webhooks : "receives"
    payments ||--o{ webhook_deliveries : "notifies"
    tenants ||--o{ webhook_deliveries : "target_of"

    payment_gateways {
        uuid id PK
        string code UK "e2pay|e2pay_unit_b|midtrans|..."
        string driver "e2pay|midtrans|xendit"
        string name
        boolean is_active
    }

    payment_channels {
        uuid id PK
        uuid payment_gateway_id FK
        string code "UK (payment_gateway_id, code), e.g. E2PAY_BCA_VA"
        string category "VA|QRIS|EWALLET|OTC|CARD|IB|BNPL"
        string name
        string icon "bca|qris|ovo|credit-card|..."
        bigint min_amount
        bigint max_amount "nullable"
        int default_expiry_minutes
        boolean supports_cancel
        int sort_order
        boolean is_active
    }

    tenants {
        uuid id PK
        string name
        string app_id UK "immutable, e.g. sig-connect"
        string environment "sandbox|production, mutable"
        uuid payment_gateway_id FK "not null, mutable"
        string api_key UK "sig_*"
        text secret_key "encrypted"
        string webhook_url "nullable"
        string redirect_url "nullable"
        boolean is_active
    }

    payments {
        uuid id PK
        uuid tenant_id FK
        uuid payment_gateway_id FK "snapshot at creation"
        string environment "sandbox|production, snapshot at creation"
        string reference_id UK "PAY-ULID"
        string external_order_id
        string idempotency_key "UK (tenant_id, idempotency_key)"
        string idempotency_hash
        string checkout_token UK
        bigint amount
        string currency "IDR"
        string description "nullable"
        string status "PENDING|PAID|EXPIRED|CANCELLED|FAILED|REFUNDED"
        string anomaly_flag "nullable: DUPLICATE_PAYMENT|LATE_PAYMENT"
        string customer_name
        string customer_email
        string customer_phone
        json metadata "nullable"
        string redirect_url "resolved from request or tenant default"
        timestamp expires_at "controlled by SIG Pay"
        timestamp paid_at "nullable"
    }

    payment_attempts {
        uuid id PK
        uuid payment_id FK
        uuid payment_gateway_id FK
        uuid payment_channel_id FK
        string gateway_order_id UK "ATT-ULID (<= 32 chars)"
        string gateway_reference_id "nullable"
        string channel_code "snapshot of payment_channels.code"
        bigint amount
        string currency
        string status "PENDING|PAID|FAILED|EXPIRED|CANCELLED|SUPERSEDED"
        string instruction_type "VA_NUMBER|QR_STRING|PAYMENT_CODE|REDIRECT_URL|FORM_POST"
        json instruction_payload "standardized UI data"
        json raw_gateway_response
        timestamp expires_at "synced with gateway"
        timestamp paid_at "nullable"
        timestamp cancelled_at "nullable"
    }

    gateway_webhooks {
        uuid id PK
        uuid payment_attempt_id FK "nullable if unmatched"
        string gateway_code
        string gateway_order_id "nullable"
        boolean signature_valid
        json headers
        json payload
        string processing_status "PROCESSED|IGNORED|DUPLICATE|FAILED"
        string note "nullable"
    }

    webhook_deliveries {
        uuid id PK
        uuid payment_id FK
        uuid tenant_id FK
        string event "payment.paid|payment.expired|payment.cancelled|payment.failed"
        string target_url
        json payload
        string signature
        int http_status "nullable"
        text response_body "nullable"
        int attempt_count
        timestamp next_retry_at "nullable"
        string status "PENDING|SUCCESS|FAILED"
    }
```

> [!IMPORTANT]
> - **Snapshot Invariant:** `payments.payment_gateway_id` dan `payments.environment` disalin dari `Tenant` saat pembuatan `Payment` agar mutasi `Tenant` tidak merusak transaksi `PENDING` ([ADR 0004](./adr/0004-mutable-tenant-environment-with-payment-snapshots.md)).
> - **Idempotency Constraint:** Unique `(tenant_id, idempotency_key)` mencegah duplikasi tagihan; `idempotency_hash` (`externalOrderId`, `amount`, `currency`, `redirectUrl`) menolak konflik payload dengan HTTP `409 Conflict`.
> - **Gateway Order ID Limit:** `payment_attempts.gateway_order_id` (`ATT-{ULID}`, 30 karakter) wajib `<= 32` karakter demi batas `oID`/`ReferenceNo` pada API requery & void E2Pay.
> - **Credential Fail-Closed:** Kredensial tiap `PaymentGateway` disimpan hanya di `.env` → `Modules/Gateway/config/config.php` (`gateway.gateways.{code}.{sandbox|production}`). Mengikat/mengubah `Tenant` ke environment yang kredensialnya kosong atau gateway nonaktif ditolak `422`, dan adapter tetap fail-closed saat runtime.

---

## 3. Alur Pembayaran End-to-End

### 3.1 Hosted Payment Page & Ganti Channel (Best-Effort Cancel)

```mermaid
sequenceDiagram
    actor Customer
    participant App as SIG Connect (Tenant)
    participant SIGPay as SIG Pay Backend
    participant UI as SIG Pay Hosted UI (FE)
    participant GW as PaymentGateway (E2Pay)

    App->>SIGPay: POST /api/v1/payments (HMAC + X-Idempotency-Key)
    SIGPay-->>App: 201 Created (referenceId, checkoutToken, checkoutUrl, expiresAt)
    App->>Customer: Redirect ke checkoutUrl

    Customer->>UI: Buka Hosted Payment Page
    UI->>SIGPay: GET /api/v1/checkout/{checkoutToken}
    SIGPay-->>UI: Detail Payment + daftar PaymentChannel aktif (dikelompokkan by category)

    Customer->>UI: Pilih BCA VA lalu klik Continue
    UI->>SIGPay: POST /api/v1/checkout/{checkoutToken}/attempts (channelCode: E2PAY_BCA_VA)
    SIGPay->>GW: Direct Server 1.4.0 Charge (ATT-001, env dari Payment.environment)
    GW-->>SIGPay: Nomor VA + expiry
    SIGPay-->>UI: activeAttempt (instructionType: VA_NUMBER, instructionPayload)

    Note over Customer,GW: Customer berubah pikiran, ganti ke QRIS
    Customer->>UI: Pilih QRIS lalu klik Continue
    UI->>SIGPay: POST /api/v1/checkout/{checkoutToken}/attempts (channelCode: E2PAY_CIMB_QRIS)
    SIGPay->>GW: Best-effort Cancel ATT-001 (jika supports_cancel)
    SIGPay->>SIGPay: ATT-001 = CANCELLED (berhasil) atau SUPERSEDED (gagal/tidak didukung)
    SIGPay->>GW: Direct Server 1.4.0 Charge (ATT-002)
    GW-->>SIGPay: QR string + expiry
    SIGPay-->>UI: activeAttempt (instructionType: QR_STRING)
```

- **Khusus `CREDIT_CARD` pada E2Pay:** `E2PayAdapter::charge()` tidak memanggil Direct Server; ia mengembalikan `instructionType = FORM_POST` menuju E2Pay Hosted Payment Page (`POST {PaymentHost}/RMS/pay/{MerchantID}/`) sehingga backend SIG Pay tidak pernah menerima PAN/CVV.

### 3.2 Penyelesaian Pembayaran: Webhook S2S & Redirect ke SIG Connect

```mermaid
sequenceDiagram
    actor Customer
    participant GW as PaymentGateway (E2Pay)
    participant SIGPay as SIG Pay Backend
    participant Queue as Queue Worker (Webhook)
    participant App as SIG Connect (Tenant)

    GW->>SIGPay: POST /api/v1/gateways/e2pay_default/webhook (S2S notify)
    SIGPay->>SIGPay: Simpan GatewayWebhook (audit log)
    SIGPay->>SIGPay: Lock PaymentAttempt & Payment (FOR UPDATE), verifikasi gateway_code + skey + amount + currency
    SIGPay->>SIGPay: Update PaymentAttempt = PAID & Payment = PAID
    SIGPay-->>Queue: DB::afterCommit -> dispatch PaymentStatusChanged
    SIGPay-->>GW: Gateway ACK (CBTOKEN:MPSTATOK atau 200 OK + POST treq=1)

    Queue->>App: POST tenant.webhook_url (HMAC-SHA256, retry maks 5x)

    alt Channel Inline (VA, QRIS, OTC)
        Customer->>SIGPay: Hosted UI polling GET /api/v1/checkout/{token}
        SIGPay-->>Customer: status = PAID + redirectUrl
        Customer->>App: Browser redirect ke redirectUrl?referenceId=...&externalOrderId=...&status=PAID
    else Channel Redirect / Hosted CC
        GW->>SIGPay: Browser POST /api/v1/gateways/e2pay_default/redirect
        SIGPay->>SIGPay: Verifikasi skey + POST treq=1 ACK ke E2Pay
        alt Payment PAID / EXPIRED / CANCELLED
            SIGPay-->>Customer: HTTP 303 GET -> tenant redirectUrl?referenceId=...&externalOrderId=...&status=...
        else Attempt gagal/cancel & Payment masih PENDING
            SIGPay-->>Customer: HTTP 303 GET -> Hosted Payment Page SIG Pay (pilih channel lain)
        end
    end
```

### 3.3 Auto-Expiry, Tenant Cancel, & Rekonsiliasi

1. **Auto-Expiry (tiap 1 menit):** `ExpireStalePaymentsCommand` mengunci `Payment` `PENDING` yang melewati `expires_at`, menandai `EXPIRED` beserta attempt `PENDING`-nya, lalu memicu `PaymentStatusChanged` via `DB::afterCommit`.
2. **Tenant Cancel:** `POST /api/v1/payments/{referenceId}/cancel` mengunci `Payment` `PENDING`, menjalankan *best-effort cancel* pada `PaymentAttempt` aktif, menandai `Payment` `CANCELLED`, dan memicu `PaymentStatusChanged`.
3. **Rekonsiliasi (tiap 5 menit + manual admin sync):** `ReconcilePendingAttemptsCommand` dan `POST /api/v1/admin/payments/{id}/sync` memanggil `PaymentGatewayAdapterInterface::checkStatus()` (E2Pay `q_by_tid` / `q_by_oid`) dan menerapkan transisi status melalui alur yang sama dengan `GatewayWebhook`.

---

## 4. State Machines

### `Payment`

```mermaid
stateDiagram-v2
    [*] --> PENDING
    PENDING --> PAID : GatewayWebhook / Rekonsiliasi PAID
    PENDING --> EXPIRED : Lewat expires_at
    PENDING --> CANCELLED : Tenant cancel
    PENDING --> FAILED : Permanent failure
    PAID --> REFUNDED : Phase 2+ (hanya dari PAID)
```

- Transisi ulang ke status yang sama bersifat idempoten (no-op).
- `PAID` menerima konfirmasi `PAID` dari attempt lain → status tetap `PAID`, `anomaly_flag = DUPLICATE_PAYMENT`.
- `EXPIRED`/`CANCELLED`/`FAILED` menerima konfirmasi `PAID` terlambat → status terminal tetap dijaga, attempt ditandai `PAID`, `anomaly_flag = LATE_PAYMENT`.

### `PaymentAttempt`
- `PENDING` → `PAID` | `FAILED` | `EXPIRED` | `CANCELLED` (cancel gateway berhasil) | `SUPERSEDED` (diganti channel lain saat cancel tidak didukung/gagal).
- `SUPERSEDED` tetap dapat bertransisi ke `PAID` jika webhook terlambat masuk (memicu deteksi anomali di atas).

### `WebhookDelivery`
- 1 record per event perubahan status `Payment`: `PENDING` → `SUCCESS` (HTTP 2xx) atau `FAILED` (setelah 5 percobaan: 1m, 5m, 30m, 2j, 6j). Retry manual admin mengembalikan `status = PENDING` pada record yang sama.

---

## 5. Standar Keamanan & Operasional

1. **S2S HMAC Anti-Replay:** Canonical string `"{METHOD}\n{PATH}\n{TIMESTAMP}\n{SHA256(rawBody)}"`, signature `hash_hmac('sha256', $canonical, $tenantSecretKey)`, toleransi `X-Timestamp` ±300 detik, dan `X-Api-Key` berformat `sig_*` (netral environment).
2. **Anti Cross-Gateway Forgery:** `/api/v1/gateways/{gatewayCode}/webhook` dan `/redirect` wajib memverifikasi bahwa `{gatewayCode}` cocok dengan `PaymentGateway` milik `PaymentAttempt`, signature cocok memakai kredensial `.env` pada `Payment.environment`, serta `amount` dan `currency` cocok.
3. **Secret Hygiene:** `tenants.secret_key` terenkripsi di DB (`encrypted` cast) dan hanya tampil sekali saat create/rotate; kredensial `PaymentGateway` hanya ada di `.env`/config server dan tidak pernah diekspos via HTTP/DB.
4. **Queue & Scheduler:** Production menjalankan persistent Redis Queue Worker (tanpa `--stop-when-empty`) dan Laravel Scheduler (`schedule:run`) tiap menit.
