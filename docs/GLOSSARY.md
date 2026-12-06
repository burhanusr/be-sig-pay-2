# SIG Pay

Pusat payment gateway internal PT Saraswanti Indo Genetech yang menghubungkan aplikasi internal ke berbagai penyedia layanan pembayaran eksternal.

## Language

**Tenant**:
Aplikasi internal PT Saraswanti Indo Genetech yang terintegrasi ke SIG Pay untuk memproses pembayaran.
_Avoid_: Application, Merchant, Client

**Vendor**:
Penyedia layanan payment gateway eksternal seperti E2Pay/Fiuu, Midtrans, atau Xendit.
_Avoid_: Gateway, Provider, Driver

**VendorAccount**:
Konfigurasi akun merchant dan kredensial milik SIG pada satu **Vendor** untuk lingkungan Sandbox atau Production.
_Avoid_: Merchant, VendorConfig

**PaymentMethod**:
Kode metode pembayaran standar milik SIG Pay yang dipetakan ke channel pembayaran milik masing-masing **Vendor**.
_Avoid_: PaymentChannel, TxnChannel

**Payment**:
Satu tagihan pembayaran yang dibuat oleh **Tenant** untuk satu pesanan atau invoice milik customer.
_Avoid_: Transaction, Order

**PaymentAttempt**:
Satu percobaan pembayaran ke **VendorAccount** untuk sebuah **Payment** menggunakan satu **PaymentMethod** tertentu.
_Avoid_: Charge, VendorTransaction

**VendorCallback**:
Satu notifikasi masuk dari **Vendor** ke SIG Pay yang melaporkan perubahan status **PaymentAttempt**.
_Avoid_: InboundWebhook, IPN

**WebhookDelivery**:
Satu catatan pengiriman notifikasi keluar dari SIG Pay ke **Tenant** ketika status **Payment** berubah, beserta riwayat percobaan pengirimannya.
_Avoid_: WebhookLog
