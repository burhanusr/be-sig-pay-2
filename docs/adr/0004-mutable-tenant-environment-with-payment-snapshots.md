# Mutable Tenant Environment with Payment-Level Snapshots

Satu record **Tenant** mewakili satu aplikasi internal dengan kolom `environment` (`sandbox` atau `production`) dan tautan `payment_gateway_id` yang dapat diubah oleh admin, menggunakan satu pasang kredensial S2S netral-environment (`api_key` dan `secret_key`). Untuk melindungi transaksi berjalan dari perubahan konfigurasi **Tenant**, setiap **Payment** menyimpan snapshot `environment` dan `payment_gateway_id` saat dibuat.

## Considered Options

- **Immutable single-environment Tenant records (`pk_sbx_*` / `pk_live_*`)**: Memaksa admin membuat dua record **Tenant** terpisah dan mengganti kredensial di aplikasi internal saat berpindah dari sandbox ke production. Ditolak agar pengelolaan satu aplikasi internal lebih sederhana dan pergantian environment maupun gateway dapat dilakukan langsung pada record **Tenant** yang sama.

## Consequences

- Mengubah `environment` atau `payment_gateway_id` pada **Tenant** hanya berlaku untuk **Payment** baru; **Payment** `PENDING` yang sudah terlanjur dibuat tetap menyelesaikan alur attempt, webhook, redirect, dan rekonsiliasi pada snapshot `environment` dan **PaymentGateway** awalnya.
