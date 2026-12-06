# Vendor-Agnostic Payment Methods and Centralized Routing Seam

SIG Pay defines a canonical catalog of **PaymentMethod** codes (e.g., `VA_BCA`, `QRIS`, `CREDIT_CARD`) mapped per **Vendor** adapter, and routes every **PaymentAttempt** through a single `VendorRoutingService` rather than reading **Tenant** vendor defaults inline. In phase 1 each **Tenant** simply configures one default **VendorAccount** for Sandbox and one for Production, while preserving a clean seam for tenant-specific dynamic routing rules (such as routing by customer tier or transaction amount) without rewriting the **Payment** or **Vendor** modules.

## Considered Options

- **Vendor pass-through channel codes (e.g., `E2PAY_BCA_VA`, `bca`)**: Avoids maintaining a mapping table, but rejected because it tightly couples **Tenant** integrations and Hosted Checkout to a single vendor and breaks Direct API calls whenever a **Tenant** switches vendors or enables dynamic routing across vendors.
- **Full rule-engine UI from day one**: Rejected per simplicity-first principles since dynamic routing is initially only anticipated for one or a few **Tenant** applications.

## Consequences

- Hosted Checkout dynamically lists only the **PaymentMethod** entries supported and enabled on the resolved **VendorAccount**, so vendor-specific channels remain usable without polluting other vendors.
- **Payment** accepts optional caller `metadata` (e.g., `customerTier`) and stores `vendor_account_id` on **PaymentAttempt**, allowing future routing rules to be added in one place (`VendorRoutingService`).
