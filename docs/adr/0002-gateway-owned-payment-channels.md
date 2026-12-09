# Gateway-Owned Payment Channels

Setiap **PaymentGateway** memiliki daftar **PaymentChannel**-nya sendiri secara langsung (beserta metadata standar seperti kategori pembayaran, nama tampilan, ikon/logo, batas nominal, dan masa berlaku), tanpa tabel katalog channel lintas-gateway maupun tabel mapping 3-lapis. Hosted Payment Page menampilkan channel dari atribut standar tersebut serta merender instruksi bayar dari format instruksi standar yang dikembalikan backend, sehingga UI tetap agnostik terhadap kode spesifik tiap gateway.

## Considered Options

- **Global 3-tier catalog (`PaymentMethod` -> `PaymentChannel` -> `VendorChannel`)**: Memungkinkan routing dinamis lintas gateway untuk channel yang sama, tetapi menambah kompleksitas skema dan pemetaan saat setiap **Tenant** hanya terhubung ke satu **PaymentGateway** aktif. Ditolak demi kesederhanaan.
