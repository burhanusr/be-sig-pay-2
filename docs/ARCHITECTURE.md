# System Architecture — `be-sig-pay-2`

`be-sig-pay-2` adalah pusat payment gateway internal PT Saraswanti Indo Genetech yang menghubungkan seluruh aplikasi internal (**Tenant**) ke berbagai penyedia payment gateway eksternal (**Vendor**: Simulator, E2Pay/Fiuu, dan siap untuk Midtrans/Xendit) melalui arsitektur **Modular Monolith** di Laravel 13 (`nwidart/laravel-modules`).

Dokumen terkait: [PRD.md](./PRD.md) · [GLOSSARY.md](./GLOSSARY.md) · [CODE_STYLE.md](./CODE_STYLE.md) · [API_CONTRACT.md](./API_CONTRACT.md) · [ADR 0001](./adr/0001-separate-payment-and-payment-attempt.md) · [ADR 0002](./adr/0002-vendor-agnostic-methods-and-routing-seam.md) · [ADR 0003](./adr/0003-api-error-contract-and-exception-handling.md) · [ADR 0004](./adr/0004-api-route-namespaces-and-trust-boundaries.md) · [ADR 0005](./adr/0005-server-managed-vendor-account-credentials.md)

---

## 1. Peta Modul & Arah Ketergantungan

Sistem dibagi menjadi **5 modul** di bawah `Modules/` dengan arah ketergantungan searah (tanpa circular dependency):

```mermaid
flowchart LR
    Auth["Auth<br/>Sanctum, RBAC, SVG CAPTCHA"]
    Vendor["Vendor<br/>Vendor, VendorAccount, PaymentMethod, PaymentChannel, VendorChannel, Adapters"]
    Tenant["Tenant<br/>Internal Apps, S2S Keys, Default Vendor"]
    Payment["Payment<br/>Payment, PaymentAttempt, Checkout, Callbacks, Reconciliation"]
    Webhook["Webhook<br/>Outbound WebhookDelivery & Retry Queue"]

    Tenant --> Vendor
    Payment --> Tenant
    Payment --> Vendor
    Payment -. "PaymentStatusChanged (Event)" .-> Webhook
    Webhook --> Tenant
```

### Tanggung Jawab Masing-Masing Modul

| Modul | Tanggung Jawab Utama | Tabel Milik Modul |
|---|---|---|
| **`Auth`** | Autentikasi admin portal berbasis Laravel Sanctum, SVG CAPTCHA custom, rate limiting login, RBAC (`super_admin`, `operator`, `viewer`), serta kolom kesiapan SSO internal. | `users`, `personal_access_tokens` |
| **`Tenant`** | Registrasi aplikasi internal SIG, pengelolaan pasangan API key & secret key (terpisah Sandbox & Production), middleware autentikasi S2S HMAC (`tenant.signature`), penandatanganan outbound webhook per environment, konfigurasi `sandbox_webhook_url`/`prod_webhook_url` & `sandbox_default_redirect_url`/`prod_default_redirect_url`, serta pilihan `VendorAccount` default per environment. | `tenants` |
| **`Vendor`** | Pusat registry master `Vendor` (global kill-switch), registry `VendorAccount` berbasis server/seeder (hanya-baca di Admin Portal; kredensial rahasia dikelola eksklusif di `.env` → `Modules/Vendor/config/config.php` per `code`, lihat ADR 0005), katalog 2-tier `PaymentMethod` → `PaymentChannel`, pemetaan `VendorChannel` (kode vendor, batas `min`/`max`, expiry, `supports_cancel`), serta implementasi `VendorAdapterInterface` (`SimulatorAdapter`, `E2PayFiuuAdapter`, dan siap untuk `Midtrans`, `Xendit`). | `vendors`, `vendor_accounts`, `payment_methods`, `payment_channels`, `vendor_channels` |
| **`Payment`** | Inti alur pembayaran: pembuatan `Payment` (S2S + idempotency), sesi Hosted Checkout, eksekusi `PaymentAttempt` (Direct API & Hosted Checkout), ganti channel bayar (Best-Effort Cancel), pemilihan vendor via `VendorRoutingService`, pencatatan & pemrosesan `VendorCallback`, kedaluwarsa (`expires_at`), pembatalan oleh `Tenant`, dan rekonsiliasi status ke vendor. | `payments`, `payment_attempts`, `vendor_callbacks` |
| **`Webhook`** | Mendengar event `PaymentStatusChanged`, menandatangani payload HMAC-SHA256, mengirim notifikasi keluar ke `Tenant` via Queue Worker dengan exponential backoff retry (5x) pada 1 record `WebhookDelivery`, dan menyediakan retry manual dari admin. | `webhook_deliveries` |

### Aturan Batas Modul (Karpathy Guidelines — *Simplicity First*)

1. **Satu Database MySQL:** Seluruh modul berbagi satu instance MySQL, dengan migration dan Model Eloquent yang dikelola di masing-masing `Modules/<Name>/`.
2. **Mutasi Lintas Modul Wajib Lewat Service Pemilik:** Modul lain dilarang melakukan `create`/`update`/`delete` langsung ke tabel modul lain.
3. **Tanpa Interface Spekulatif:** Inject concrete Service langsung (`TenantService`, `VendorService`, `VendorRoutingService`). Interface hanya dibuat ketika memang ada banyak implementasi nyata — yaitu **`VendorAdapterInterface`**.
4. **Read Lintas Modul Pragmatis:** Untuk menampilkan relasi di API Resource atau list admin (mis. nama `Tenant` di daftar `Payment`), diperbolehkan memakai relasi Eloquent `belongsTo` / eager loading biasa agar tetap sederhana dan menghindari N+1 tanpa menambah layer mapper/repository buatan.
5. **Sinkron vs Asinkron:** Komunikasi dalam satu request (validasi `Tenant`, charge ke `Vendor`) dipanggil sinkron lewat Service. Queue asinkron hanya dipakai untuk pekerjaan yang butuh isolasi jaringan & retry (`WebhookDelivery` via event `PaymentStatusChanged`, dipicu di dalam `DB::afterCommit`).

---

## 2. Struktur Direktori Modul

```text
be-sig-pay-2/
├── app/
│   ├── Exceptions/ApiExceptionHandler.php
│   └── Providers/ResponseMacroServiceProvider.php
├── docs/
│   ├── ARCHITECTURE.md
│   ├── API_CONTRACT.md
│   ├── CODE_STYLE.md
│   ├── GLOSSARY.md
│   └── adr/
└── Modules/
    ├── Auth/
    ├── Tenant/
    ├── Vendor/
    │   └── app/
    │       ├── Contracts/VendorAdapterInterface.php
    │       ├── Adapters/
    │       │   ├── SimulatorAdapter.php
    │       │   └── E2PayFiuuAdapter.php
    │       └── Services/VendorService.php
    ├── Payment/
    │   └── app/
    │       ├── Events/PaymentStatusChanged.php
    │       ├── Services/
    │       │   ├── PaymentService.php
    │       │   ├── HostedCheckoutService.php
    │       │   ├── VendorRoutingService.php
    │       │   ├── VendorCallbackService.php
    │       │   └── ReconciliationService.php
    │       └── Console/
    │           ├── ExpireStalePaymentsCommand.php
    │           └── ReconcilePendingAttemptsCommand.php
    └── Webhook/
        └── app/
            ├── Listeners/EnqueueWebhookOnPaymentStatusChanged.php
            ├── Jobs/DeliverTenantWebhookJob.php
            └── Services/WebhookDeliveryService.php
```

---

## 3. Model Data Inti

Seluruh primary key menggunakan UUID (`HasUuids`) dan nama kolom menggunakan `snake_case`.

```mermaid
erDiagram
    vendors ||--o{ vendor_accounts : "has"
    vendors ||--o{ vendor_channels : "supports"
    payment_methods ||--o{ payment_channels : "groups"
    payment_channels ||--o{ vendor_channels : "mapped_by"
    vendor_accounts ||--o{ tenants : "sandbox_vendor_account_id / prod_vendor_account_id"
    vendor_accounts ||--o{ payment_attempts : "executes"
    tenants ||--o{ payments : "owns"
    payments ||--o{ payment_attempts : "has"
    payment_attempts ||--o{ vendor_callbacks : "receives"
    payments ||--o{ webhook_deliveries : "notifies"
    tenants ||--o{ webhook_deliveries : "target_of"

    tenants {
        uuid id PK
        string name
        string app_id UK
        string sandbox_api_key UK
        text sandbox_secret_key "encrypted"
        string prod_api_key UK
        text prod_secret_key "encrypted"
        uuid sandbox_vendor_account_id FK "nullable"
        uuid prod_vendor_account_id FK "nullable"
        string sandbox_webhook_url "nullable"
        string prod_webhook_url "nullable"
        string sandbox_default_redirect_url "nullable"
        string prod_default_redirect_url "nullable"
        boolean is_active
    }

    vendors {
        uuid id PK
        string code UK "simulator|e2pay_fiuu|..."
        string name
        boolean is_active
    }

    vendor_accounts {
        uuid id PK
        uuid vendor_id FK
        string code UK "simulator_sandbox|e2pay_sandbox|e2pay_production|..."
        string name
        string environment "sandbox|production"
        boolean is_active
    }

    payment_methods {
        uuid id PK
        string code UK "VA|QRIS|EWALLET|OTC|CARD|IB|BNPL"
        string name
        int sort_order
        boolean is_active
    }

    payment_channels {
        uuid id PK
        uuid payment_method_id FK
        string code UK "VA_BCA|QRIS|EWALLET_OVO|CREDIT_CARD|..."
        string name
        int sort_order
        boolean is_active
    }

    vendor_channels {
        uuid id PK
        uuid vendor_id FK
        uuid payment_channel_id FK
        string vendor_channel_code
        bigint min_amount
        bigint max_amount "nullable"
        int default_expiry_minutes
        boolean supports_cancel
        boolean is_active
    }

    payments {
        uuid id PK
        uuid tenant_id FK
        string environment "sandbox|production"
        string reference_id UK "PAY-ULID"
        string external_order_id
        string idempotency_key
        string idempotency_hash
        string checkout_token UK
        bigint amount
        string currency
        string status "PENDING|PAID|EXPIRED|CANCELLED|FAILED|REFUNDED"
        string anomaly_flag "nullable: DUPLICATE_PAYMENT|LATE_PAYMENT"
        json customer_info
        json metadata "nullable: e.g. customerTier"
        string redirect_url
        timestamp expires_at "controlled by SIG Pay"
        timestamp paid_at
    }

    payment_attempts {
        uuid id PK
        uuid payment_id FK
        uuid vendor_account_id FK
        string vendor_order_id UK "ATT-ULID"
        string vendor_reference_id "nullable"
        string payment_channel_code
        string status "PENDING|PAID|FAILED|EXPIRED|CANCELLED|SUPERSEDED"
        string instruction_type "VA_NUMBER|QR_STRING|PAYMENT_CODE|REDIRECT_URL|FORM_POST"
        json instruction_payload "vendor-agnostic UI data"
        json raw_vendor_response
        timestamp expires_at "synced with vendor"
        timestamp paid_at
    }

    vendor_callbacks {
        uuid id PK
        uuid payment_attempt_id FK "nullable if unmatched"
        string vendor_code
        string vendor_order_id
        boolean signature_valid
        json headers
        json payload
        string processing_status "PROCESSED|IGNORED|DUPLICATE|FAILED"
        string note
    }

    webhook_deliveries {
        uuid id PK
        uuid payment_id FK
        uuid tenant_id FK
        string event "payment.paid|payment.expired|payment.cancelled|payment.failed"
        string target_url
        json payload
        string signature
        int http_status
        text response_body
        int attempt_count
        timestamp next_retry_at
        string status "PENDING|SUCCESS|FAILED"
    }
```

> [!IMPORTANT]
> - Uniqueness constraint `(tenant_id, environment, idempotency_key)` pada tabel `payments` mencegah duplikasi tagihan. `idempotency_hash` dipakai untuk mendeteksi konflik payload (HTTP `409 Conflict`).
> - `vendor_account_id` berada pada `payment_attempts` (bukan dikunci mati di `payments`) untuk mendukung dynamic routing per attempt di masa depan ([ADR 0002](./adr/0002-vendor-agnostic-methods-and-routing-seam.md)).
> - `vendor_order_id` (`ATT-{ULID}`, 30 karakter) **wajib dijaga `<= 32` karakter** agar kompatibel dengan batas panjang `oID` / `ReferenceNo` pada API rekonsiliasi & pembatalan eksternal (seperti Fiuu `q_by_oid` dan `VoidPendingNonCash`).
> - `expires_at` pada `payments` dan `payment_attempts` **diatur sepenuhnya oleh SIG Pay** agar selalu sinkron dengan batas waktu yang didukung oleh vendor dan channel terkait.

---

## 4. Alur Payment End-to-End

### 4.1 Alur A: Hosted Checkout & Ganti Metode Bayar (Best-Effort Cancel)

```mermaid
sequenceDiagram
    actor Customer
    participant Tenant as Tenant Backend
    participant Payment as SIG Pay (Payment)
    participant Router as VendorRoutingService
    participant Vendor as Payment Vendor

    Tenant->>Payment: POST /api/v1/payments (HMAC + Idempotency-Key, tanpa paymentChannel)
    Payment-->>Tenant: 201 Created (referenceId, checkoutToken, checkoutUrl, expiresAt)
    Tenant->>Customer: Redirect ke checkoutUrl

    Customer->>Payment: GET /api/v1/checkout/{token}
    Payment->>Router: Resolve VendorAccount & daftar PaymentChannel aktif
    Payment-->>Customer: Detail Payment + channel bayar tersedia

    Customer->>Payment: POST /api/v1/checkout/{token}/attempts (paymentChannel: VA_BCA)
    Payment->>Router: Resolve VendorAccount
    Payment->>Vendor: Charge (vendorOrderId: ATT-001, channel VA BCA)
    Vendor-->>Payment: Nomor VA + expiry
    Payment-->>Customer: Instruksi bayar VA BCA (ATT-001 PENDING)

    Note over Customer,Vendor: Customer berubah pikiran, ganti ke QRIS (tanpa batas jumlah ganti)
    Customer->>Payment: POST /api/v1/checkout/{token}/attempts (paymentChannel: QRIS)
    Payment->>Vendor: Best-effort Cancel ATT-001 (jika didukung)
    alt Cancel Vendor Berhasil
        Payment->>Payment: Tandai ATT-001 = CANCELLED
    else Vendor Tidak Mendukung / Gagal
        Payment->>Payment: Tandai ATT-001 = SUPERSEDED
    end
    Payment->>Vendor: Charge (vendorOrderId: ATT-002, channel QRIS)
    Vendor-->>Payment: String QRIS + expiry
    Payment-->>Customer: Instruksi bayar QRIS (ATT-002 PENDING)
```

### 4.2 Alur B: Direct API (Tanpa Halaman Checkout SIG Pay)

```mermaid
sequenceDiagram
    participant Tenant as Tenant Backend
    participant Payment as SIG Pay (Payment)
    participant Router as VendorRoutingService
    participant Vendor as Payment Vendor

    Tenant->>Payment: POST /api/v1/payments (HMAC + Idempotency-Key + paymentChannel: VA_BCA)
    Payment->>Payment: Buat Payment (PAY-001, PENDING)
    Payment->>Router: Resolve VendorAccount (context: tenant, env, amount, channel, metadata)
    Payment->>Vendor: Charge (vendorOrderId: ATT-001)
    Vendor-->>Payment: Instruksi bayar + vendorReferenceId + expiry
    Payment-->>Tenant: 201 Created (Payment + activeAttempt beserta instruction)
```

> [!NOTE]
> - Khusus **`CREDIT_CARD`**, baik lewat Hosted Checkout maupun Direct API, `instruction_type` selalu berupa **`REDIRECT_URL` atau `FORM_POST`** menuju halaman resmi milik Vendor (hosted 3DS). Backend SIG Pay tidak pernah menerima, memproses, atau menyimpan PAN/CVV kartu kredit.
> - Karena beberapa vendor (seperti E2Pay/Fiuu) mengarahkan browser customer kembali ke `ReturnURL` menggunakan **HTTP `POST`** (yang akan ditolak `405 Method Not Allowed` bila langsung menuju route SPA frontend statis), `ReturnURL` vendor selalu diarahkan ke endpoint backend SIG Pay (`POST|GET /api/v1/callbacks/vendors/{vendorCode}/return`) yang memverifikasi/mengirim ACK (`treq=1` bila diperlukan) lalu melakukan redirect **HTTP `303 See Other` (`GET`)** ke halaman Hosted Checkout SIG Pay atau `redirect_url` milik **Tenant**.

### 4.3 Alur C: Vendor Callback & Outbound Webhook Delivery

```mermaid
sequenceDiagram
    participant Vendor as Payment Vendor
    participant Payment as SIG Pay (Payment)
    participant Queue as Queue Worker (Webhook)
    participant Tenant as Tenant Backend

    Vendor->>Payment: POST /api/v1/callbacks/vendors/{vendorCode}
    Payment->>Payment: Simpan VendorCallback (raw audit log)
    Payment->>Payment: Cari PaymentAttempt by vendor_order_id (FOR UPDATE)
    Payment->>Payment: Verifikasi vendor_code cocok + signature via VendorAccount milik attempt + nominal & currency cocok

    alt Payment masih PENDING (walau attempt SUPERSEDED)
        Payment->>Payment: Update PaymentAttempt = PAID & Payment = PAID
        Payment-->>Queue: DB::afterCommit -> dispatch PaymentStatusChanged
    else Payment sudah PAID tapi callback PAID dari attempt berbeda
        Payment->>Payment: Update PaymentAttempt = PAID, set Payment.anomaly_flag = DUPLICATE_PAYMENT
    else Status sama (idempotent)
        Payment->>Payment: Tandai VendorCallback = DUPLICATE (no-op)
    end
    Payment-->>Vendor: Vendor-specific ACK (mis. CBTOKEN:MPSTATOK / 200 OK)

    Queue->>Queue: Buat 1 record WebhookDelivery (status: PENDING)
    loop Maks 5 percobaan (backoff: 1m, 5m, 30m, 2j, 6j)
        Queue->>Tenant: POST webhook_url (X-Webhook-Signature, X-Webhook-Timestamp)
        alt HTTP 2xx
            Queue->>Queue: Update WebhookDelivery = SUCCESS (selesai)
        else Timeout / Non-2xx
            Queue->>Queue: Increment attempt_count & release job dengan delay (pada record yang sama)
        end
    end
```

### 4.4 Alur D: Rekonsiliasi & Pembatalan

1. **Rekonsiliasi Terjadwal (setiap 5 menit):** `ReconcilePendingAttemptsCommand` mencari `PaymentAttempt` yang masih `PENDING` (berumur > 2 menit hingga sesaat setelah `expires_at`), memanggil `VendorAdapterInterface::checkStatus()` ke API vendor, dan jika status di vendor sudah berubah (`PAID`/`FAILED`/`EXPIRED`), memproses transisi status melalui alur yang sama dengan callback (termasuk memicu `PaymentStatusChanged`). Admin juga dapat menjalankan sync manual per `Payment` dari dashboard.
2. **Kedaluwarsa Terjadwal (setiap 1 menit):** `ExpireStalePaymentsCommand` mengunci (`lockForUpdate()`) `Payment` berstatus `PENDING` yang melewati `expires_at` di dalam `DB::transaction`, menandai `EXPIRED`, dan memicu `PaymentStatusChanged` setelah commit.
3. **Pembatalan oleh Tenant:** `POST /api/v1/payments/{referenceId}/cancel` mengunci `Payment` (harus `PENDING`), melakukan best-effort cancel terhadap `PaymentAttempt` aktif ke vendor, mengubah status `Payment` menjadi `CANCELLED`, dan memicu `PaymentStatusChanged`.

---

## 5. State Machine

### `Payment`

```mermaid
stateDiagram-v2
    [*] --> PENDING
    PENDING --> PAID : Callback / Rekonsiliasi PAID
    PENDING --> EXPIRED : Lewat expires_at
    PENDING --> CANCELLED : Tenant cancel
    PENDING --> FAILED : Vendor permanent failure
    PAID --> REFUNDED : Fase berikutnya (hanya dari PAID)
```

- Transisi ulang ke status yang sama bersifat idempoten (no-op).
- `EXPIRED`, `CANCELLED`, dan `FAILED` adalah terminal — tidak dapat berpindah ke `REFUNDED`.
- Jika `Payment` sudah `PAID` lalu menerima konfirmasi `PAID` dari `PaymentAttempt` lain, status tetap `PAID` dan `anomaly_flag` diisi `DUPLICATE_PAYMENT`.
- Jika `Payment` sudah terminal (`EXPIRED`/`CANCELLED`/`FAILED`) lalu menerima konfirmasi `PAID` yang telat masuk dari vendor, status terminal tetap dijaga, attempt terkait ditandai `PAID`, dan `anomaly_flag` diisi `LATE_PAYMENT` untuk tindak lanjut finance.

### `PaymentAttempt`

- `PENDING` -> `PAID` | `FAILED` | `EXPIRED` | `CANCELLED` (cancel ke vendor berhasil) | `SUPERSEDED` (diganti metode lain saat vendor tidak mendukung/gagal cancel).
- `SUPERSEDED` masih dapat berubah ke `PAID` apabila callback pembayaran telat masuk dari vendor.

### `WebhookDelivery`

- Satu record per event perubahan status `Payment`.
- `PENDING` -> `SUCCESS` (HTTP 2xx) atau `FAILED` (gagal setelah 5 percobaan: 1m, 5m, 30m, 2j, 6j).
- Retry manual oleh admin mengembalikan `status = PENDING` pada record yang sama dan mengantrekannya ulang.

---

## 6. Seam Dynamic Routing (`VendorRoutingService`)

```php
// Konteks routing yang diterima VendorRoutingService
$vendorAccount = $this->vendorRoutingService->resolve(
    tenant: $tenant,
    environment: $environment,
    amount: $amount,
    paymentChannelCode: $paymentChannelCode, // nullable saat baru buka Hosted Checkout
    metadata: $metadata,                     // mis. ['customerTier' => 'platinum']
);
```

- **Fase 1 (Rilis Awal):** Mengembalikan `$tenant->sandboxVendorAccount` atau `$tenant->prodVendorAccount` sesuai environment.
- **Fase 2 (Jika Tenant Tertentu Butuh Routing Dinamis):** Tambahkan tabel rule opsional per `tenant_id` (kondisi `customerTier`, rentang `amount`, `paymentChannelCode`, prioritas) dan evaluasi di dalam `VendorRoutingService::resolve()` tanpa mengubah controller, `PaymentService`, maupun adapter `Vendor`.

---

## 7. Standar Keamanan & Operasional

1. **S2S HMAC Anti-Replay:**
   - Canonical string: `"{METHOD}\n{PATH}\n{TIMESTAMP}\n{SHA256(rawBody)}"`
   - Signature: `hash_hmac('sha256', $canonical, $tenantSecretKey)`
   - Validasi `X-Timestamp` maksimal selisih ±300 detik.
   - Prefix `X-Api-Key` (`pk_sbx_*` vs `pk_live_*`) otomatis menentukan environment (`sandbox` vs `production`) dan kunci rahasia yang dipakai.
2. **Idempotency Conflict Protection:** Reuse `X-Idempotency-Key` dengan hash payload (`externalOrderId`, `amount`, `currency`, `paymentChannel`) berbeda ditolak dengan HTTP `409 Conflict`.
3. **Anti Cross-Vendor Callback Forgery:** Callback ke `/api/v1/callbacks/vendors/{vendorCode}` wajib memverifikasi bahwa `{vendorCode}` cocok dengan `VendorAccount` milik `PaymentAttempt`, signature valid memakai kredensial terenkripsi milik `VendorAccount` tersebut (tanpa fallback secret hardcoded di production), serta `amount` dan `currency` cocok dengan `Payment`.
4. **Kredensial & Secret Hygiene:** `secret_key` dan `vendor_credentials` terenkripsi di DB (`encrypted` cast) dan tidak pernah muncul pada endpoint `GET` list/detail.
5. **Admin Portal Auth:** Laravel Sanctum Bearer token + RBAC (`super_admin`, `operator`, `viewer`) + rate limiting + SVG CAPTCHA custom single-use di Cache. Kolom `auth_provider` dan `sso_subject` disiapkan pada tabel `users` untuk integrasi SSO internal di masa depan.
6. **Queue Worker & Scheduler:** Production WAJIB menjalankan Queue Worker persisten di bawah Supervisor (atau container worker terpisah) dengan driver Redis — dilarang memakai `--stop-when-empty`. Scheduler Laravel (`schedule:run`) berjalan tiap menit untuk expiration & rekonsiliasi.
