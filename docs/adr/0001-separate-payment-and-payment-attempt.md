# Separate Payment and PaymentAttempt for Channel Switching

We separate a **Tenant**'s billing request (**Payment**) from each individual execution against a **VendorAccount** (**PaymentAttempt**) so customers can freely switch **PaymentChannel** options while keeping a single stable `referenceId` for internal applications. When a customer switches channels on Hosted Checkout, SIG Pay attempts a best-effort cancel on the active **PaymentAttempt** at the vendor (`CANCELLED` if succeeded, `SUPERSEDED` if unsupported or failed) and creates a new **PaymentAttempt** with a unique vendor order ID under the same **Payment**.

## Considered Options

- **Single `Payment` table (cancel old `Payment` and create a new `Payment`)**: Simpler internal schema inside SIG Pay, but rejected because switching **PaymentChannel** changes the `referenceId` exposed to **Tenant** applications—forcing every internal app to reconcile via `externalOrderId`, ignore intermediate cancellation webhooks, and handle split rows per order in admin monitoring.

## Consequences

- Each **PaymentAttempt** owns its own `vendor_account_id`, `vendor_order_id`, `payment_channel_code`, payment instructions, and expiry synced to the vendor, which also prepares the schema for future dynamic per-channel or per-rule vendor routing.
- Late callbacks from a `SUPERSEDED` attempt are still traceable: if the parent **Payment** is still `PENDING`, the payment is accepted as `PAID`; if already `PAID`, the payment status stays unchanged and a `DUPLICATE_PAYMENT` anomaly is flagged for finance follow-up.
