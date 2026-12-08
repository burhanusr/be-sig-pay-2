# API Route Namespaces and Trust Boundaries

SIG Pay exposes four distinct trust boundaries with incompatible authentication schemes and network exposure requirements on one Laravel application, so we partition routes by prefix: public customer checkout under `/api/v1/checkout/*` (`checkoutToken`), public inbound **Vendor** notifications under `/api/v1/callbacks/vendors/*` (vendor-specific signatures), S2S **Tenant** integrations under `/api/v1/payments/*` (`tenant.signature` HMAC-SHA256), and internal Admin Portal control-plane resources under `/api/v1/admin/*` alongside `/api/v1/auth/*` (Sanctum Bearer + RBAC). Keeping `/admin` as the control-plane namespace prevents direct route collisions with S2S `/api/v1/payments/*` and lets infrastructure teams restrict internal dashboard endpoints to intranet/VPN access with two simple Nginx/WAF prefix rules (`/api/v1/admin/*` and `/api/v1/auth/*`) rather than maintaining an allowlist of every individual resource path.

## Considered Options

- **Drop `/admin` from portal routes and move S2S to `/api/v1/s2s/payments/*`**: Gives shorter dashboard URLs (`/api/v1/tenants`, `/api/v1/vendors`, `/api/v1/payments`), but forces Nginx/WAF rules to enumerate every individual control-plane resource prefix (easy to miss when adding new endpoints) and makes external-facing S2S **Tenant** URLs less idiomatic than `/api/v1/payments/*`.
- **Rename `/admin` to `/portal` or `/backoffice` (or move `/auth` under `/admin/auth`)**: Equally viable for firewall isolation and slightly more neutral for `operator` and `viewer` roles, but rejected because `/admin` is an established industry term for the control-plane surface, `/api/v1/auth/*` stays flexible for future corporate SSO flows, and renaming brings churn with no functional gain.

## Consequences

- `/api/v1/admin/*` designates the **Admin Portal control plane**, not exclusively the `super_admin` role—`operator` and `viewer` roles access permitted endpoints under `/api/v1/admin/*` governed by granular `can:<permission>` gates.
- Production reverse-proxy / WAF rules should expose `/api/v1/checkout/*` and `/api/v1/callbacks/vendors/*` publicly, restrict `/api/v1/payments/*` to internal **Tenant** application networks where applicable, and restrict `/api/v1/admin/*` and `/api/v1/auth/*` to SIG intranet/VPN access.
