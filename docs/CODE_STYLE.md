# Backend (Laravel 13) Code Style Guide — `be-sig-pay-2`

Coding, layering, and naming standards for `be-sig-pay-2`.

---

## 1. Architecture & Layering

- **Modular Monolith (`nwidart/laravel-modules`):** Code lives flat under `Modules/<ModuleName>/` (`Auth`, `Gateway`, `Tenant`, `Payment`, `Webhook`).
- **Unidirectional Flow:** `Route -> Form Request -> Controller -> Service -> Model -> API Resource`.
- **Allowed Folders under `Modules/<Name>/app/`:** `Http/{Controllers,Requests,Resources,Middleware}`, `Services`, `Models`, `Enums` (plus `Events`, `Listeners`, `Jobs`, `Console` when async/scheduled work is required; `Contracts`, `Adapters`, `Data` exclusively inside `Modules/Gateway/app/` for `PaymentGatewayAdapterInterface`).
- **No `DTOs/` folder:** Pass validated data between Controller, Middleware, and Service as associative `camelCase` `$dto` arrays (`array<string, mixed>`). Reserve `app/Data/` strictly for value objects of polymorphic interfaces (`PaymentGatewayAdapterInterface`).
- **Pragmatic Cross-Module Rules:** Inject concrete Services directly (`TenantService`, `GatewayService`). Route all cross-module writes through the owning Service; use standard Eloquent `belongsTo` / eager loading for display reads.
- **Boundary Casing:**
  - **Outside (SIG Pay JSON API & query strings):** Strict `camelCase` *(except inbound external gateway webhook/redirect payloads)*.
  - **Inside (Database & Eloquent models):** Strict `snake_case`.
- **Envelopes & IDs:** Use `response()->success(...)`, `BusinessException`, `ApiExceptionHandler`, and UUID PKs (`HasUuids`). Read `env()` exclusively inside `config/*.php`.

---

## 2. Naming & Formatting Rules

1. **Name by Domain Outcome, Not Acquisition:** Use `$pendingPayment`, `$activeAttempt`, `$paymentGateway`, `$webhookSignature` — never `$fetchedPayment`, `$queryResult`, `$responseData`.
2. **Canonical Vocabulary:** Follow [GLOSSARY.md](./GLOSSARY.md) across classes, tables, routes, and variables (`PaymentGateway`, `PaymentChannel`, `Environment`, `Tenant`, `Payment`, `PaymentAttempt`, `GatewayWebhook`, `WebhookDelivery`).
3. **Adjacent Negation (`!`):** Keep `!` directly next to its operand (`!$tenant`, `!$payment->isPaid()`).
4. **Laravel Pint:** Format PHP files with `vendor/bin/pint`.
5. **No `strict_types`:** Omit `declare(strict_types=1);` in PHP files.
6. **SQLite / MySQL Parity:** Use `string` columns paired with PHP backed Enum casts (avoid MySQL-only `ENUM` columns) so SQLite `:memory:` tests and MySQL production behave identically.

---

## 3. Routes (`Modules/<ModuleName>/routes/api.php`)

- Omit `->name(...)` on API routes.
- Toggle active flags with `PUT '{id}/status'` accepting `{"isActive": boolean}`.
- Protect route groups by trust boundary:
  - **Admin (`/api/v1/admin/*`):** `auth:sanctum` + `can:<resource.action>`.
  - **Tenant S2S (`/api/v1/payments/*`):** `tenant.signature` (HMAC-SHA256).
  - **Public Hosted Checkout (`/api/v1/checkout/*`):** `throttle:60,1`, authorized by `checkoutToken`.
  - **Inbound Gateway (`/api/v1/gateways/{gatewayCode}/webhook` & `/redirect`):** Public entry; verify cryptographic signature inside the resolved `PaymentGatewayAdapterInterface` before any state mutation.

---

## 4. Form Requests & Controllers

- Every SIG Pay controller action accepting input — including `index()` — uses a dedicated Form Request validating `camelCase` keys only (no `snake_case` fallbacks).
- `index()` Form Requests allow-list `page`, `perPage` (max 100), `search`, `sortField`, `sortDirection`, and explicit filters.
- Keep controllers thin: extract validated fields into `$dto`, call the Service, and wrap the result in an API Resource via `response()->success(...)`. Never put queries, transactions, or business logic in controllers.

---

## 5. Services, Transactions, & Security Hygiene

- Services accept `$dto` arrays (never HTTP `Request`/`Response` objects), map `camelCase` to `snake_case`, and throw `App\Exceptions\BusinessException` with HTTP status and `SCREAMING_SNAKE_CASE` `errorCode`.
- Wrap multi-record mutations in `DB::transaction(...)`, acquire pessimistic row locks (`lockForUpdate()`) for `Payment` / `PaymentAttempt` transitions, and dispatch events/jobs (`PaymentStatusChanged`) inside `DB::afterCommit(...)`.
- Encrypt `tenants.secret_key` via Eloquent `encrypted` cast; store `PaymentGateway` secrets strictly in `.env` → `Modules/Gateway/config/config.php` (`gateway.gateways.{code}.{sandbox|production}`).
- Never accept, log, or persist credit card PAN/CVV or plaintext secrets.

---

## 6. API Resources

- All SIG Pay JSON responses go through API Resources returning `camelCase` keys, guarding relations/counts with `whenLoaded` / `whenCounted`.
- Never expose `secretKey` or gateway credentials in `index()`/`show()` resources; return `secretKey` only in dedicated one-time create/rotate resources (`TenantCreatedResource`, `TenantKeysRotatedResource`).
- Wrap paginated lists by passing `Resource::collection($paginator)` directly into `response()->success(...)` (do **not** call `->response()->getData(true)`) so `ResponseMacroServiceProvider` preserves Laravel's flat `LengthAwarePaginator` wrapper.
