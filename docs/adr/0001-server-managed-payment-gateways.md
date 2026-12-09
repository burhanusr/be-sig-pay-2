# Server-Managed Payment Gateways and Credentials

Pendaftaran **PaymentGateway** (masing-masing merepresentasikan satu akun merchant yang mencakup `sandbox` dan `production`) beserta seluruh kredensial rahasianya dikelola sepenuhnya di sisi server melalui `.env` dan konfigurasi/seeder, bukan melalui Admin API atau frontend. Admin API hanya dapat melihat daftar gateway/channel dan mengubah status aktif/nonaktif (`is_active`) untuk kebutuhan operasional.

## Considered Options

- **Admin-managed credentials in database**: Memudahkan penambahan akun merchant dari UI, tetapi memperluas permukaan risiko kebocoran rahasia dan menyulitkan manajemen konfigurasi per server. Ditolak karena kredensial payment gateway hanya boleh dikelola oleh server.
- **Separate `Vendor` and `VendorAccount` entities**: Menambah lapisan entitas yang tidak dibutuhkan saat ini. Disederhanakan menjadi satu `PaymentGateway` per akun merchant yang terdaftar di sisi server; menambah akun merchant baru di `.env`/server berarti menambah satu entitas `PaymentGateway`.
