# SIG Pay

Pusat manajemen payment gateway internal PT Saraswanti Indo Genetech yang menghubungkan aplikasi internal ke payment gateway pihak ketiga melalui satu Hosted Payment Page terpusat.

## Language

**PaymentGateway**:
Satu akun merchant milik SIG pada penyedia payment gateway pihak ketiga (seperti E2Pay, Midtrans, atau Xendit) yang mencakup seluruh **Environment** (`sandbox` dan `production`) dan hanya didaftarkan serta dikonfigurasi di sisi server.
_Avoid_: Vendor, VendorAccount, Provider, Driver

**PaymentChannel**:
Satu saluran pembayaran spesifik yang dimiliki langsung oleh sebuah **PaymentGateway** (seperti BCA Virtual Account, QRIS, OVO, atau Kartu Kredit) dan dikelompokkan berdasarkan kategori pembayaran untuk ditampilkan di Hosted Payment Page.
_Avoid_: VendorChannel, SubMethod, TxnChannel

**Environment**:
Lingkungan `sandbox` atau `production` yang menentukan endpoint dan kredensial **PaymentGateway** yang dipakai saat memproses pembayaran.
_Avoid_: Mode, Stage

**Tenant**:
Satu aplikasi internal PT Saraswanti Indo Genetech (seperti SIG Connect) yang terhubung ke tepat satu **PaymentGateway** dengan satu **Environment** aktif (`sandbox` atau `production`) yang dapat diubah, serta konfigurasi `webhook_url` dan `redirect_url`.
_Avoid_: Application, Merchant, Client

**Payment**:
Satu tagihan pembayaran yang dibuat oleh **Tenant** untuk satu pesanan milik customer dan dibayar melalui Hosted Payment Page SIG Pay, dengan snapshot **Environment** dan **PaymentGateway** pada saat dibuat.
_Avoid_: Transaction, Order

**PaymentAttempt**:
Satu percobaan pembayaran ke **PaymentGateway** untuk sebuah **Payment** menggunakan satu **PaymentChannel** tertentu; satu **Payment** dapat memiliki lebih dari satu **PaymentAttempt** jika customer mengganti channel sebelum pembayaran lunas.
_Avoid_: Charge, VendorTransaction

**GatewayWebhook**:
Satu notifikasi S2S masuk dari **PaymentGateway** ke SIG Pay yang melaporkan perubahan status **PaymentAttempt**.
_Avoid_: VendorCallback, InboundWebhook, IPN

**WebhookDelivery**:
Satu catatan pengiriman notifikasi keluar dari SIG Pay ke `webhook_url` milik **Tenant** ketika status **Payment** berubah, beserta riwayat percobaan pengirimannya.
_Avoid_: WebhookLog, OutboundCallback
