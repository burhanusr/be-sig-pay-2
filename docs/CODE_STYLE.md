# Backend (Laravel 13) Code Style Guide — `be-sig-pay-2`

This guide defines the coding, layering, and naming standards for the `be-sig-pay-2` payment gateway backend.

---

## 1. Architecture & Guiding Principles

- **Modular Monolith (`nwidart/laravel-modules`):** Domain code lives flat under `Modules/<ModuleName>/` (`Auth`, `Tenant`, `Vendor`, `Payment`, `Webhook`).
- **Strict Layering & Module Folder Structure:** Control flow is strictly unidirectional:
  **`Route -> Form Request -> Controller -> Service -> Model -> API Resource`**
  Every module under `Modules/<ModuleName>/app/` MUST use only the standard folders: `Http/{Controllers,Requests,Resources,Middleware}`, `Services`, `Models`, and `Enums` (plus `Events`, `Listeners`, `Jobs`, `Console` only when a module requires async/scheduled work).
  - **No `DTOs/` folder:** Data passed between Controller, Middleware, and Service MUST use associative `$dto` / return arrays (`array<string, mixed>`), never separate `DTOs/` classes.
  - **Strict `app/Data/` exception:** `app/Data/` is permitted **only** for polymorphic `interface` contract value objects with multiple real implementations (currently exclusively `VendorAdapterInterface` in `Modules/Vendor/app/Data/`). Do NOT create `app/Data/` or `app/DTOs/` in other modules without explicit architectural discussion and agreement first.
- **Minimalist Senior Dev (Karpathy Guidelines & Ponytail):**
  - Write only the code that needs to exist—smallest complete change that fully solves the task. Zero speculative abstractions, zero unnecessary Repository/Mapper wrappers, no extra packages when native Laravel features suffice (e.g., Native `Gate` + `UserRole` enum for fixed RBAC roles).
  - Inject concrete Services directly across modules (`TenantService`, `VendorService`, etc.). Define an interface only when multiple real implementations exist (e.g., `VendorAdapterInterface` for `Simulator`, `E2PayFiuu`, `Midtrans`, `Xendit`).
  - Cross-module **writes/mutations** MUST go through the owning module's Service. Cross-module **reads** for display/API Resources may use standard Eloquent `belongsTo` / eager loading to stay simple and avoid N+1 queries.
- **Boundary Casing:**
  - **Outside (SIG Pay API Boundary):** Strict `camelCase` for incoming JSON bodies, URL query strings, and outgoing API Resource JSON envelopes. *(Exception: inbound `VendorCallback` endpoints preserve raw external vendor request/response formats.)*
  - **Inside (Database / Model):** Strict `snake_case` for database columns, Eloquent model attributes, and relationships.
- **Contract & Identifiers:**
  - Responses follow [API_CONTRACT.md](./API_CONTRACT.md) using `response()->success(...)`, `BusinessException`, and `ApiExceptionHandler`.
  - Primary keys are UUIDs (`HasUuids`).
  - Never call `env()` outside `config/*.php` so `php artisan config:cache` always works safely.

---

## 2. Cross-Cutting Naming & Formatting Rules

1. **Name Variables by Outcome/Value, Not by Acquisition:** Name every variable, property, and parameter after **what its value represents in the domain**, NEVER after how it was fetched or computed.
   - **Good:** `$pendingPayment`, `$activeAttempt`, `$sandboxVendorAccount`, `$payableAmount`, `$webhookSignature`
   - **Bad:** `$fetchedPayment`, `$queryResult`, `$getAttempt`, `$calculatedAmount`, `$responseData`
2. **Canonical Domain Vocabulary:** Follow [GLOSSARY.md](./GLOSSARY.md) consistently across models, services, routes, variables, and documentation (`Tenant`, `Vendor`, `VendorAccount`, `PaymentMethod`, `PaymentChannel`, `VendorChannel`, `Payment`, `PaymentAttempt`, `VendorCallback`, `WebhookDelivery`).
3. **No Space After Negation Operator (`!`):** NEVER put a space between `!` and the negated expression (`!$tenant`, `!$this->isPaid()`, NOT `! $tenant`).
4. **Laravel Pint:** Format all PHP files exclusively with Laravel Pint (`vendor/bin/pint`).
5. **No Strict Types Declaration:** Do **NOT** declare `declare(strict_types=1);` in any PHP file.
6. **Database Casing & Portability:** All migrations, database columns, Eloquent attributes, and relationship names MUST use strict `snake_case`. Use `string` columns paired with PHP backed Enum casts (avoid MySQL-only `ENUM` columns) so migrations run identically on SQLite `:memory:` tests and MySQL production.

---

## 3. Routes (`Modules/<ModuleName>/routes/api.php`)

1. **No Route Names:** Do **NOT** append `->name(...)` to API routes.
2. **Status Endpoints:** Always use RESTful `PUT '{id}/status'` with payload `{"isActive": boolean}` for toggling active status.
3. **Auth & Middleware by Route Group:**
   - **Admin Portal (`/api/v1/admin/*`):** Protected with `auth:sanctum` and granular `middleware('can:<resource.action>')`.
     ```php
     Route::middleware(['auth:sanctum'])->prefix('v1/admin/tenants')->group(function () {
         Route::get('', [TenantController::class, 'index'])->middleware('can:tenants.view');
         Route::post('', [TenantController::class, 'store'])->middleware('can:tenants.manage');
         Route::get('{id}', [TenantController::class, 'show'])->middleware('can:tenants.view');
         Route::put('{id}', [TenantController::class, 'update'])->middleware('can:tenants.manage');
         Route::put('{id}/status', [TenantController::class, 'updateStatus'])->middleware('can:tenants.manage');
         Route::post('{id}/rotate-keys', [TenantController::class, 'rotateKeys'])->middleware('can:tenants.manage');
     });
     ```
   - **S2S Tenant API (`/api/v1/payments/*`):** Protected with `tenant.signature` (HMAC-SHA256 verification).
     ```php
     Route::middleware(['tenant.signature'])->prefix('v1/payments')->group(function () {
         Route::post('', [PaymentController::class, 'store']);
         Route::get('{referenceId}', [PaymentController::class, 'show']);
         Route::post('{referenceId}/cancel', [PaymentController::class, 'cancel']);
     });
     ```
   - **Public Hosted Checkout (`/api/v1/checkout/*`):** Rate-limited (`throttle:60,1`), authorized via capability `checkoutToken`.
   - **Inbound Vendor Callbacks (`/api/v1/callbacks/vendors/{vendorCode}`):** Public HTTP entry; cryptographic signature verification MUST run inside the resolved `VendorAdapterInterface` before any state transition.

---

## 4. Form Requests (`Modules/<ModuleName>/app/Http/Requests/`)

1. **Mandatory for All SIG Pay Actions:** Every controller method accepting input—**including `index()`**—MUST have a dedicated Form Request class (`TenantIndexRequest`, `StoreTenantRequest`, `StorePaymentRequest`, `SelectPaymentChannelRequest`). *(Raw inbound vendor callback endpoints are validated by their respective vendor adapter.)*
2. **Index Request Validation:** Always allow-list pagination, sorting, and filter keys:
   ```php
   public function rules(): array
   {
       return [
           'page' => ['nullable', 'integer', 'min:1'],
           'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
           'search' => ['nullable', 'string'],
           'sortField' => ['nullable', 'string', 'in:name,code,createdAt,isActive'],
           'sortDirection' => ['nullable', 'string', 'in:asc,desc'],
           'isActive' => ['nullable', 'boolean'],
       ];
   }
   ```
3. **Strict `camelCase` Keys:** Form Request rules MUST validate `camelCase` keys only (`externalOrderId`, `paymentChannel`, `sandboxVendorAccountId`, `sandboxWebhookUrl`, `isActive`). Never include `snake_case` fallbacks.

---

## 5. Controllers & The `$dto` Pattern (`Modules/<ModuleName>/app/Http/Controllers/`)

1. **Thin Controllers:** Controllers coordinate HTTP input/output only. Never write database queries, `DB::transaction(...)`, or business logic in controllers.
2. **The `$dto` Pattern:** Extract validated data into an explicit `$dto` array directly inside the controller, preserving `camelCase` keys from `$request->validated(...)`:

   ```php
   public function store(StoreTenantRequest $request): JsonResponse
   {
       $dto = [
           'name' => $request->validated('name'),
           'appId' => $request->validated('appId'),
           'sandboxVendorAccountId' => $request->validated('sandboxVendorAccountId'),
           'prodVendorAccountId' => $request->validated('prodVendorAccountId'),
           'sandboxWebhookUrl' => $request->validated('sandboxWebhookUrl'),
           'prodWebhookUrl' => $request->validated('prodWebhookUrl'),
           'sandboxDefaultRedirectUrl' => $request->validated('sandboxDefaultRedirectUrl'),
           'prodDefaultRedirectUrl' => $request->validated('prodDefaultRedirectUrl'),
           'isActive' => $request->validated('isActive', true),
       ];

       $createdTenant = $this->tenantService->create($dto);

       return response()->success(
           new TenantCreatedResource($createdTenant),
           'Tenant created successfully.',
           201
       );
   }
   ```

---

## 6. Services & Models (`Modules/<ModuleName>/app/Services/` & `Models/`)

1. **Service Responsibilities:** Encapsulates business rules, database queries, state transitions, and external vendor HTTP calls.
2. **Input & Mapping:** Services accept the `camelCase` `$dto` array and map keys to the model's `snake_case` columns.
3. **Database Transactions & Side Effects:**
   - Wrap multi-record or multi-table mutations in `DB::transaction(function () use ($dto) { ... })`.
   - Use pessimistic row locking (`lockForUpdate()`) on `Payment` / `PaymentAttempt` state transitions to prevent race conditions between callbacks, expiration, and method switching.
   - Always dispatch events or queued jobs (e.g., `PaymentStatusChanged`) inside `DB::afterCommit(...)` so queue workers never read uncommitted database state.
4. **No HTTP Objects in Services:** Services MUST NEVER accept `Request`, `Response`, or session objects.
5. **Business Exceptions:** Throw `App\Exceptions\BusinessException` (message, HTTP status, optional `errorCode`) from Services for domain/business rule violations so `ApiExceptionHandler` renders a consistent JSON error envelope.
6. **Security & Data Hygiene:**
   - Encrypt **Tenant** `secret_key` columns at rest via Eloquent `encrypted` casts; store **VendorAccount** secrets exclusively in server `.env` variables mapped inside `Modules/Vendor/config/config.php` (never persisted in DB or accepted via HTTP payloads — see ADR 0005).
   - Never accept, log, or persist raw Credit Card PAN or CVV2 anywhere in the backend (credit cards use vendor hosted/redirect pages only).
   - Never log raw API secrets or plaintext credentials.

---

## 7. API Resources (`Modules/<ModuleName>/app/Http/Resources/`)

1. **Mandatory Transformation:** API Resources are MANDATORY for all SIG Pay JSON responses.
2. **Strict `camelCase` Output:** Every key returned by `toArray()` MUST be `camelCase`.
3. **Safe Conditional Relations:** Always guard optional relations and counts with `whenLoaded` / `whenCounted`:
   ```php
   return [
       'id' => $this->id,
       'name' => $this->name,
       'appId' => $this->app_id,
       'sandboxApiKey' => $this->sandbox_api_key,
       'prodApiKey' => $this->prod_api_key,
       'sandboxWebhookUrl' => $this->sandbox_webhook_url,
       'prodWebhookUrl' => $this->prod_webhook_url,
       'sandboxDefaultRedirectUrl' => $this->sandbox_default_redirect_url,
       'prodDefaultRedirectUrl' => $this->prod_default_redirect_url,
       'isActive' => (bool) $this->is_active,
       'paymentsCount' => $this->whenCounted('payments', $this->payments_count),
       'sandboxVendorAccount' => $this->whenLoaded('sandboxVendorAccount', fn () => new VendorAccountResource($this->sandboxVendorAccount)),
       'prodVendorAccount' => $this->whenLoaded('prodVendorAccount', fn () => new VendorAccountResource($this->prodVendorAccount)),
       'createdAt' => $this->created_at?->toIso8601String(),
       'updatedAt' => $this->updated_at?->toIso8601String(),
   ];
   ```
4. **Secret Protection:** General `index()` / `show()` resources MUST NEVER expose decrypted **Tenant** `secret_key` or server-side **VendorAccount** credential values (`VendorAccountResource` exposes only non-secret `code`, `configuredCredentialKeys`, and `credentialsConfigured`). Return `secretKey` only in dedicated one-time creation or key-rotation responses (e.g., `TenantCreatedResource`).
5. **Pagination Enveloping:** Wrap paginated collections with `Resource::collection($paginator)->response()->getData(true)` inside `response()->success(...)` so native Laravel pagination keys (`current_page`, `per_page`, `total`, `data`, `last_page`) are preserved while items serialize in `camelCase`.
