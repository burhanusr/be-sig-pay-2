# Auth Module Specification

**Status:** ready-for-agent

## Problem Statement

Admin portal operators and engineers need secure authentication and role-based access control to manage **Tenant** records, toggle **PaymentGateway** and **PaymentChannel** availability, monitor **Payment** and **GatewayWebhook** records, and retry failed **WebhookDelivery** jobs. Currently, the RBAC permission matrix in the existing Auth module still uses legacy `vendors.view` and `vendors.manage` permission names that conflict with the canonical `PaymentGateway` domain vocabulary.

## Solution

Retain the existing Laravel Sanctum authentication, single-use SVG CAPTCHA, login rate-limiting lockout, and SSO-readiness infrastructure in the `Auth` module, and align its native Gate RBAC permission matrix to the canonical `gateways.view` and `gateways.manage` permissions across the three roles (`super_admin`, `operator`, `viewer`).

## User Stories

1. As an admin user, I want to request a single-use SVG CAPTCHA before logging in, so that automated credential-stuffing attacks are blocked.
2. As an admin user, I want to log in with my email, password, and valid CAPTCHA code to receive an expiring Sanctum Bearer token, so that I can access the Admin Portal API securely.
3. As an admin user, I want failed login attempts to trigger a temporary lockout per email and IP address, so that brute-force password guessing is prevented.
4. As an authenticated admin user, I want to fetch my active profile and granted permissions, so that the Admin Portal frontend renders only the actions I am authorized to perform.
5. As an authenticated admin user, I want to log out and revoke my current Bearer token immediately, so that compromised or finished sessions cannot be reused.
6. As a `super_admin`, I want full permissions including `gateways.manage` and `tenants.manage`, so that I can toggle **PaymentGateway** / **PaymentChannel** status and administer **Tenant** credentials.
7. As an `operator`, I want read access (`gateways.view`, `tenants.view`, `payments.view`, `webhooks.view`) plus operational permissions (`payments.create_demo`, `payments.reconcile`, `webhooks.retry`), so that I can test sandbox flows, reconcile stuck payments, and retry failed webhooks without changing tenant keys or gateway switches.
8. As a `viewer`, I want strictly read-only permissions (`gateways.view`, `tenants.view`, `payments.view`, `webhooks.view`), so that finance or audit staff can inspect transactions safely without mutating system state.
9. As an inactive admin user, I want all Gate authorization checks to deny my requests even if a token was previously issued, so that deactivated accounts immediately lose access.
10. As an admin portal frontend, I want to query the SSO status endpoint, so that I know whether corporate SSO login is enabled or local login should be shown.

## Implementation Decisions

- **Module scope:** Keep the existing `Auth` module foundation (users with UUID PKs, Sanctum tokens with 8-hour TTL, single-use 3-minute cache-backed SVG CAPTCHA, 5-failure/5-minute login lockout, SSO readiness columns `auth_provider` and `sso_subject`, and `/api/v1/auth/*` endpoints).
- **RBAC permission alignment:** Replace `vendors.view` and `vendors.manage` with `gateways.view` and `gateways.manage` in the fixed `UserRole` enum and native Laravel Gate registration:
  - `super_admin`: `gateways.view`, `gateways.manage`, `tenants.view`, `tenants.manage`, `payments.view`, `payments.create_demo`, `payments.reconcile`, `webhooks.view`, `webhooks.retry`.
  - `operator`: `gateways.view`, `tenants.view`, `payments.view`, `payments.create_demo`, `payments.reconcile`, `webhooks.view`, `webhooks.retry`.
  - `viewer`: `gateways.view`, `tenants.view`, `payments.view`, `webhooks.view`.
- **Deactivated user guardrail:** Every Gate definition checks both active user status and role permission membership.

## Testing Decisions

- **Testing seam:** Exercise HTTP endpoints (`/api/v1/auth/*`) and Laravel Gate authorization checks directly through feature tests using SQLite `:memory:`, testing observable HTTP statuses, response envelopes, token revocation, CAPTCHA single-use expiry, lockout behavior, and exact role permission arrays.
- **Modules tested:** `Auth` feature tests covering login, logout, profile, CAPTCHA, SSO status, and RBAC permission grants/denials for `super_admin`, `operator`, `viewer`, and inactive users.
- **Prior art:** Existing `Auth` feature test suite in the repository.

## Out of Scope

- Full corporate SSO OAuth/OIDC/SAML authentication flow (only readiness columns and status endpoint are included in Phase 1).
- Dynamic database-managed roles or custom permission assignment UI.
- Self-service admin registration or password reset emails.

## Further Notes

Aligning `vendors.*` to `gateways.*` is a prerequisite before the `Gateway` module registers its `/api/v1/admin/gateways` and `/api/v1/admin/payment-channels` routes.
