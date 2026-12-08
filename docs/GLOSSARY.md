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
Identitas akun merchant milik SIG pada satu **Vendor** untuk satu lingkungan Sandbox atau Production yang dikelola di sisi server dan tertaut ke kredensial rahasia milik SIG pada **Vendor** tersebut.
_Avoid_: Merchant, VendorConfig

**PaymentMethod**:
Kelompok cara pembayaran standar di SIG Pay seperti Virtual Account, QRIS, E-Wallet, Retail OTC, atau Kartu Kredit.
_Avoid_: PaymentCategory, ChannelCategory

**PaymentChannel**:
Saluran pembayaran spesifik di bawah satu **PaymentMethod** (seperti BCA Virtual Account, OVO, atau QRIS) yang dapat dipetakan ke berbagai **Vendor** melalui **VendorChannel**.
_Avoid_: TxnChannel, SubMethod

**VendorChannel**:
Pemetaan antara satu **Vendor** dan satu **PaymentChannel** yang mendefinisikan kode channel milik vendor serta batasan operasionalnya.
_Avoid_: VendorPaymentMethod, ChannelMapping

**Payment**:
Satu tagihan pembayaran yang dibuat oleh **Tenant** untuk satu pesanan atau invoice milik customer.
_Avoid_: Transaction, Order

**PaymentAttempt**:
Satu percobaan pembayaran ke **VendorAccount** untuk sebuah **Payment** menggunakan satu **PaymentChannel** tertentu.
_Avoid_: Charge, VendorTransaction

**VendorCallback**:
Satu notifikasi masuk dari **Vendor** ke SIG Pay yang melaporkan perubahan status **PaymentAttempt**.
_Avoid_: InboundWebhook, IPN

**WebhookDelivery**:
Satu catatan pengiriman notifikasi keluar dari SIG Pay ke **Tenant** ketika status **Payment** berubah, beserta riwayat percobaan pengirimannya.
_Avoid_: WebhookLog
