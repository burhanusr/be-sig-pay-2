---
status: accepted
---

# Single-Channel `Payment` with Cancel-and-Recheckout Flow (Remove `PaymentAttempt`)

Supersedes [ADR-0003](./0003-separate-payment-and-payment-attempt.md).

`SIG Pay` removes the `PaymentAttempt` entity and stores the single selected `PaymentChannel` and gateway charge instruction directly on `Payment`. A `Payment` binds to at most one `PaymentChannel` (selecting the same channel while still `PENDING` is idempotent; selecting a different channel is rejected with HTTP 409) and uses `Payment.reference_id` (`PAY-{ULID}`) directly as the `PaymentGateway` order reference (`GatewayWebhook` links directly to `Payment`). When a customer wants to switch payment methods—or cancel before choosing a method—they invoke `POST /api/v1/checkout/{checkoutToken}/cancel`, which checks gateway status first when a channel is already assigned (failing closed with HTTP 503 on requery errors, or settling to `PAID` if already paid), performs a best-effort gateway void, transitions `Payment` to terminal `CANCELLED`, dispatches `payment.cancelled` to the `Tenant`, and redirects the browser to `cancelUrl` (falling back to `resultUrl`) so the `Tenant` can initiate a fresh checkout.

## Considered Options

- **Keep `PaymentAttempt` and allow multi-attempt switching inside `SIG Pay` (previous ADR-0003)**: Rejected because maintaining two lifecycle layers (`Payment` vs `PaymentAttempt`), separate gateway order IDs, multi-attempt quotas, and cross-attempt conflict tracking added unnecessary schema and operational complexity when tenants already support re-creating checkout orders cleanly once a `Payment` is cancelled.
- **Map `CANCELLED` to `FAILED` at the tenant boundary**: Rejected because voluntary customer cancellations should remain distinct from technical gateway failures in audit history and UI reporting.
- **Late-settle `CANCELLED` payments when a delayed `PAID` webhook arrives**: Rejected because once `Payment` is `CANCELLED` the customer has already been returned to the `Tenant` and may have initiated a replacement order; keeping `CANCELLED` strictly terminal and raising `anomaly_flag = LATE_PAYMENT` avoids colliding with new tenant orders.

## Consequences

- `payment_attempts` table, model, enum, and nested `activeAttempt`/`attempts` resource shapes are removed; `payments` owns `payment_channel_id`, `channel_code`, `gateway_reference_id`, `instruction_type`, `instruction_payload`, `raw_gateway_response`, `result_url`, and `cancel_url` (initial migrations are updated directly and reset cleanly during pre-production development).
- Hosted checkout endpoints simplify to `POST /api/v1/checkout/{checkoutToken}/channel` and `POST /api/v1/checkout/{checkoutToken}/cancel`; selecting a channel caps `Payment.expires_at = min(Payment.expires_at, vendor/channel expires_at)`.
- Gateway `FAILED` callbacks immediately finalize `Payment` to `FAILED` and redirect to `resultUrl`, while `CANCELLED` redirects to `cancelUrl` (with `?referenceId=...`).
- `Tenant` and `Payment` replace single `redirect_url` with explicit `result_url` (`resultUrl`) for terminal outcomes (`PAID`, `FAILED`, `EXPIRED`) and optional `cancel_url` (`cancelUrl`) for voluntary cancellations.
