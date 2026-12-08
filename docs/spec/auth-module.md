# Auth Module Specification

> **Status:** Implemented (Baseline Spec)  
> **Module:** `Auth`

## Problem Statement

Internal administrators, operations staff, and auditors at PT Saraswanti Indo Genetech need a secure, role-aware way to sign in to the SIG Pay Admin Portal and manage or observe sensitive payment gateway resources (**Tenant**, **Vendor**, **VendorAccount**, **Payment**, **VendorCallback**, and **WebhookDelivery**). Without centralized authentication, bot protection, brute-force lockouts, and granular permission enforcement, administrative endpoints would be vulnerable to credential stuffing, unauthorized mutations, or accidental changes by read-only observers. At the same time, the portal must remain ready to adopt internal corporate SSO in the future without breaking the existing user data model or API surface.

## Solution

Provide a self-contained `Auth` module powered by Laravel Sanctum bearer tokens, single-use server-side SVG CAPTCHA challenges, per-account-and-IP login rate limiting, and native Laravel Gate RBAC backed by three fixed roles (`super_admin`, `operator`, `viewer`). Expose public endpoints for CAPTCHA issuance, SSO readiness discovery, and login, alongside authenticated endpoints for profile inspection and session revocation, plus idempotent seed accounts for local development and initial bootstrap.

## User Stories

1. As an admin portal user, I want to request a fresh SVG CAPTCHA challenge before signing in, so that automated login bots are blocked without relying on third-party CAPTCHA services.
2. As an admin portal user, I want the CAPTCHA challenge to be returned as an inline SVG data URI with its expiry duration, so that the frontend can render it immediately without an extra media fetch.
3. As an admin portal user, I want CAPTCHA verification to be case-insensitive and single-use, so that legitimate typing differences are accepted while replayed challenges are always rejected.
4. As an admin portal user, I want to sign in with my email, password, and CAPTCHA answer to receive a Sanctum bearer token with an 8-hour lifetime, so that I can access protected admin endpoints securely.
5. As an admin portal user, I want my email lookup during login to be trimmed and case-insensitive, so that accidental capitalization or surrounding spaces do not cause login failures.
6. As an admin portal user, I want failed login attempts with wrong email or password to return a uniform invalid-credentials error without disclosing whether the email exists, so that account enumeration is prevented.
7. As a security administrator, I want repeated failed login attempts for the same email and IP address to trigger a 5-minute lockout after 5 failures, so that brute-force password attacks are throttled.
8. As a security administrator, I want a successful login to clear the failed-attempt counter for that email and IP address, so that legitimate users are not penalized by older mistyped attempts.
9. As a security administrator, I want inactive admin accounts to be blocked from signing in even when providing valid credentials and CAPTCHA, so that deactivated staff immediately lose portal access.
10. As a security administrator, I want every successful login to record the user's last login timestamp and IP address, so that administrative access can be audited.
11. As an authenticated admin user, I want to fetch my active profile, role, permission list, authentication provider, and last login timestamp, so that the admin portal UI can render navigation and actions allowed for my role.
12. As an authenticated admin user, I want to log out and revoke my current Sanctum access token, so that my session cannot be reused after I finish working.
13. As an admin portal frontend, I want to query an SSO status endpoint before rendering the login form, so that I know whether local RBAC or corporate SSO is active and where to direct SSO sign-in.
14. As a `super_admin`, I want full read and management permissions across **Tenant**, **Vendor**, **Payment**, and **WebhookDelivery** resources, so that I can configure and operate the entire gateway.
15. As an `operator`, I want read access to **Tenant**, **Vendor**, **Payment**, and **WebhookDelivery** plus operational actions to create sandbox demo payments, manually reconcile payments, and retry webhooks—while being blocked from mutating **Tenant** or **Vendor** configurations—so that day-to-day operations stay safe.
16. As a `viewer`, I want strictly read-only permissions across **Tenant**, **Vendor**, **Payment**, and **WebhookDelivery**, so that finance and audit personnel can monitor transactions without risk of modifying state.
17. As a security administrator, I want any deactivated user to fail all RBAC gate checks even if they still hold an unexpired token, so that revoking `is_active` immediately cuts off every protected admin endpoint.
18. As a developer or operator bootstrapping an environment, I want an idempotent Auth seeder that creates default `super_admin`, `operator`, and `viewer` accounts without duplicating rows on repeated runs, so that setup and testing are repeatable.

## Implementation Decisions

- **Module Boundary**: All admin authentication, CAPTCHA generation/verification, user persistence, and RBAC permission definitions live inside the `Auth` module. Downstream modules protect their admin routes solely via `auth:sanctum` and `can:<permission>` middleware without coupling to internal Auth services.
- **Data Model & Storage**:
  - The `users` table uses UUID primary keys and `snake_case` columns (`id`, `name`, `email` unique, `password` nullable for future SSO users, `role` stored as a string cast to a PHP backed enum, `is_active`, `auth_provider` defaulting to `local_rbac`, `sso_subject` nullable, `last_login_at`, `last_login_ip`, remember token, timestamps).
  - Standard Laravel `password_reset_tokens` and `sessions` tables are included in the module's base migration, while Sanctum `personal_access_tokens` uses UUID `tokenable` morph keys for full SQLite `:memory:` and MySQL parity.
  - Password attributes are automatically hashed via model casts and hidden from serialization.
- **CAPTCHA Design**:
  - Generates a 5-character code from an unambiguous alphanumeric alphabet (omitting easily confused characters such as `0`, `O`, `1`, `I`) keyed by a UUID in Laravel Cache with a 3-minute TTL (`180` seconds).
  - Verification atomically pulls and deletes the cached entry so every CAPTCHA is strictly single-use, comparing normalized lowercase input via constant-time comparison (`hash_equals`). Invalid, expired, or reused CAPTCHAs throw a domain `BusinessException` with HTTP `422` and error code `INVALID_CAPTCHA`.
  - Renders a self-contained inline SVG (`data:image/svg+xml;base64,...`) with jittered character positions, rotation, and light interference lines so no native image extension (GD/Imagick) is required.
- **Login, Lockout & Token Lifecycle**:
  - Login validates `camelCase` input (`email`, `password`, `captchaId`, `captchaCode`) via a dedicated Form Request and verifies CAPTCHA before checking lockout or credentials.
  - Lockout is tracked per normalized `email` + client IP address via Laravel's `RateLimiter`: 5 failed password checks trigger a 5-minute (`300` seconds) lockout returning HTTP `429` (`TOO_MANY_ATTEMPTS`).
  - Failed credentials return HTTP `401` (`INVALID_CREDENTIALS`); inactive accounts return HTTP `403` (`ACCOUNT_INACTIVE`).
  - Successful logins clear the lockout bucket, update `last_login_at` and `last_login_ip`, and mint a Sanctum bearer token valid for 8 hours (`480` minutes, returned as `expiresIn: 28800` seconds).
  - Logout deletes only the caller's current access token.
- **RBAC Role Matrix**:
  - Implemented using a PHP backed enum (`UserRole`) and native Laravel `Gate` definitions registered during module boot—no third-party RBAC packages.
  - Every gate check requires both `$user->is_active === true` and membership of the permission in the user's role.
  - Canonical permission set: `tenants.view`, `tenants.manage`, `vendors.view`, `vendors.manage`, `payments.view`, `payments.create_demo`, `payments.reconcile`, `webhooks.view`, `webhooks.retry`.
  - `super_admin` receives all permissions; `operator` receives all `.view` permissions plus `payments.create_demo`, `payments.reconcile`, and `webhooks.retry`; `viewer` receives only `.view` permissions.
- **API Endpoints & Envelopes**:
  - Public routes under `/api/v1/auth`: `GET /captcha` (`throttle:30,1`), `GET /sso-status`, and `POST /login` (`throttle:10,1`).
  - Authenticated routes (`auth:sanctum`) under `/api/v1/auth`: `GET /me` and `POST /logout`.
  - All success responses use the standard `response()->success(...)` envelope with strict `camelCase` keys via dedicated API Resources; all errors flow exclusively through `BusinessException` and `ApiExceptionHandler` per ADR 0003.
- **Configuration Hygiene**:
  - Token TTL, CAPTCHA TTL, max login attempts, lockout seconds, and SSO readiness flags (`active_provider`, `enabled`, `login_url`) are read exclusively via configuration keys (`sigpay.auth.*`), never directly through `env()` in module code.
- **Idempotent Seeding**:
  - Seeds three default local accounts (`super_admin`, `operator`, `viewer`) keyed by email via `updateOrCreate`.

## Testing Decisions

- **What Makes a Good Test**: Tests verify observable HTTP responses, JSON envelopes, error codes, Sanctum token lifecycle, cache invalidation, and Gate authorization decisions against real SQLite `:memory:` storage (`RefreshDatabase`) rather than mocking internal service methods or asserting private helper details.
- **Testing Seams**:
  - **HTTP API Seam (Primary)**: Exercise `GET /api/v1/auth/captcha`, `GET /api/v1/auth/sso-status`, `POST /api/v1/auth/login`, `GET /api/v1/auth/me`, and `POST /api/v1/auth/logout` directly through Laravel's JSON test client, verifying status codes, `camelCase` payload structures, `errorCode` values, CAPTCHA single-use invalidation, 5-attempt lockout (`429`), inactive account denial (`403`), and token revocation.
  - **RBAC Gate Seam**: Verify `Gate::forUser(...)` across `super_admin`, `operator`, `viewer`, and inactive users to ensure the permission matrix holds consistently for all downstream modules.
  - **Seeder Seam**: Execute the Auth database seeder twice consecutively to confirm idempotency and expected seeded role distribution.
- **Prior Art**: This module established the project's feature-test conventions (`RefreshDatabase`, SQLite `:memory:`, real Sanctum tokens, HTTP JSON assertions, and idempotent seeder verification) used as the template for subsequent modules.

## Out of Scope

- Admin user CRUD management endpoints (creating, editing, or deactivating admin users via API).
- Password reset flows, email verification, and self-service registration.
- Full external OAuth2/OIDC/SAML SSO handshake implementation (only schema columns and the config-driven `sso-status` endpoint are included).
- Multi-factor authentication (TOTP/WebAuthn) and custom dynamic per-user permission overrides outside the three fixed roles.
- S2S HMAC authentication for **Tenant** API calls (owned by the `Tenant` module).

## Further Notes

- The `vendors.view` and `vendors.manage` permissions already defined in `Auth` directly authorize all administrative endpoints in the `Vendor` module without requiring permission matrix changes.
- Because `users.password` is nullable and `auth_provider` / `sso_subject` columns already exist, future corporate SSO integration can be added without a breaking table migration.
