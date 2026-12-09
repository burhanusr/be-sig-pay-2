---
status: superseded by ADR-0006
---

# Separate Payment and PaymentAttempt

SIG Pay memisahkan entitas **Payment** (tagihan dari **Tenant**) dari **PaymentAttempt** (eksekusi charge ke **PaymentGateway** untuk satu **PaymentChannel** tertentu). Pemisahan ini memungkinkan customer mengganti **PaymentChannel** di Hosted Payment Page selama **Payment** masih `PENDING` — attempt sebelumnya dibatalkan secara *best-effort* ke gateway dan attempt baru dibuat — tanpa mengubah identitas tagihan milik **Tenant**.

## Considered Options

- **Single `Payment` locked on first channel selection**: Lebih sederhana, tetapi memaksa customer atau **Tenant** membuat tagihan baru dari awal jika customer salah pilih bank/e-wallet.
