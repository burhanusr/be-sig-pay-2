# Vendor-Agnostic Payment Channels, Two-Tier Catalog, and Centralized Routing Seam

SIG Pay models a seeded master **Vendor** registry and separates its canonical catalog into two tiers—**PaymentMethod** (payment groups such as `VA`, `QRIS`, `EWALLET`, `OTC`, `CARD`, `IB`, `BNPL`) and **PaymentChannel** (specific channels such as `VA_BCA`, `EWALLET_OVO`, `QRIS`, `CREDIT_CARD`)—mapped per **Vendor** through **VendorChannel**, and routes every **PaymentAttempt** through a single `VendorRoutingService` rather than reading **Tenant** vendor defaults inline. In phase 1 each **Tenant** simply configures one default **VendorAccount** for Sandbox and one for Production, while preserving a clean seam for tenant-specific dynamic routing rules (such as routing by customer tier or transaction amount) without rewriting the **Payment** or **Vendor** modules.

## Considered Options

- **Vendor pass-through channel codes (e.g., `E2PAY_BCA_VA`, `bca`)**: Avoids maintaining a mapping table, but rejected because it tightly couples **Tenant** integrations and Hosted Checkout to a single vendor and breaks Direct API calls whenever a **Tenant** switches vendors or enables dynamic routing across vendors.
- **Flat single-table `payment_methods` + enum-only `vendor_code` (without `vendors` master or `payment_channels`)**: Slightly fewer tables, but rejected because conflating payment groups (`VA`, `EWALLET`) with specific channels (`VA_BCA`, `EWALLET_OVO`) prevented independent group-level toggling/ordering, lacked a global **Vendor** kill-switch in the database, and diverged from internal SIG payment vocabulary.
- **Full rule-engine UI from day one**: Rejected per simplicity-first principles since dynamic routing is initially only anticipated for one or a few **Tenant** applications.

## Consequences

- Hosted Checkout dynamically lists only **PaymentChannel** entries where all five levels (`Vendor`, `VendorAccount`, `PaymentMethod`, `PaymentChannel`, and `VendorChannel`) are active and within `min_amount`..`max_amount` bounds, while callbacks, reconciliation, and cancellation for already-created attempts continue working even after deactivation.
- **Payment** accepts optional caller `metadata` (e.g., `customerTier`) and stores `vendor_account_id` and `payment_channel_code` on **PaymentAttempt**, allowing future routing rules to be added in one place (`VendorRoutingService`).
