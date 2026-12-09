# Proxy Gateway Browser Redirects Through Backend

Untuk channel berbasis redirect (seperti E2Pay Hosted Credit Card atau sebagian E-Wallet), URL redirect browser yang dikirim ke **PaymentGateway** diarahkan terlebih dahulu ke endpoint backend SIG Pay (`/api/v1/gateways/{gatewayCode}/redirect`), bukan langsung ke SPA frontend atau `redirect_url` milik **Tenant**. Backend memverifikasi signature masuk dan mengirim ACK yang diwajibkan gateway (seperti `treq=1` pada E2Pay), lalu meneruskan browser customer via HTTP `303 See Other` (`GET`).

## Considered Options

- **Redirect directly from gateway to frontend SPA or Tenant `redirect_url`**: Ditolak karena beberapa gateway (termasuk E2Pay) mengirim browser return via HTTP `POST` yang akan menghasilkan `405 Method Not Allowed` pada SPA statis, sekaligus menghilangkan kesempatan backend SIG Pay melakukan verifikasi signature dan ACK protokol gateway.

## Consequences

- Jika status **Payment** sudah `PAID` atau terminal (`EXPIRED`/`CANCELLED`), backend mengarahkan browser ke `redirect_url` milik **Tenant** dengan query `?referenceId=...&externalOrderId=...&status=...`. Jika attempt gagal atau dibatalkan namun **Payment** masih `PENDING`, backend mengarahkan browser kembali ke Hosted Payment Page SIG Pay agar customer dapat memilih **PaymentChannel** lain.
