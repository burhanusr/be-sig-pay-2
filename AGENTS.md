# `be-sig-pay-2` Agent Guidelines

Laravel 13 modular monolith (`nwidart/laravel-modules`) serving as the centralized payment gateway hub for PT Saraswanti Indo Genetech across five modules: `Modules/{Auth,Tenant,Vendor,Payment,Webhook}`.

## Document Pointers

Read the matching document before acting on its branch:

- **Checking product scope, Phase 1 vs. Phase 2 boundaries, or updating module delivery progress** → [docs/PRD.md](./docs/PRD.md) (master module checklist & release readiness criteria).
- **Naming any class, table, column, route, or field** → [docs/GLOSSARY.md](./docs/GLOSSARY.md) (canonical domain vocabulary and `_Avoid_` list).
- **Writing or editing PHP code** → [docs/CODE_STYLE.md](./docs/CODE_STYLE.md) (layering `Route -> Form Request -> Controller -> Service -> Model -> API Resource`, `$dto` pattern, `camelCase`/`snake_case`, UUIDs, security hygiene).
- **Changing module boundaries, migrations, payment flows, events, or jobs** → [docs/ARCHITECTURE.md](./docs/ARCHITECTURE.md) (module dependency graph, ER schema, state machines, `VendorRoutingService` seam).
- **Adding or changing endpoints, payloads, HMAC S2S, webhooks, or RBAC permissions** → [docs/API_CONTRACT.md](./docs/API_CONTRACT.md) and update [sig-pay.postman_collection.json](./sig-pay.postman_collection.json) incrementally.
- **Touching `E2PayFiuuAdapter`, Fiuu callbacks/returns, requery, void, or E2Pay channel mappings** → [docs/vendor/E2PAY.md](./docs/vendor/E2PAY.md) (hosts, exact MD5/HMAC formulas, parameter casing, and protocol gotchas).
- **Reconsidering `Payment`/`PaymentAttempt` switching or vendor-agnostic routing** → [docs/adr/](./docs/adr/).

## Always-On Invariants & Gotchas

- **Repo rules override skills:** Every invariant in `AGENTS.md` and `docs/` strictly overrides any skill workflow (including `/implement`, `/implement-spec`, `/tdd`, or `/to-tickets`). In particular, **NEVER run `git commit` or `git push` without explicit instruction from the user**, even if a skill instructs otherwise.
- **Minimalist implementation:** Ship the smallest complete change that solves the task (Karpathy Guidelines & Ponytail). Inject concrete Services directly across modules; reserve interfaces for real multi-implementation seams (`VendorAdapterInterface`). Perform cross-module writes through the owning module's Service; pragmatic Eloquent reads (`belongsTo` / eager loading) are allowed for display and API Resources.
- **Flat modules & explicit route versioning:** Keep module directories and controllers flat (no `V1/` folders); prefix endpoints with `Route::prefix('v1/...')` inside each module's `routes/api.php`.
- **SQLite test / MySQL production parity:** Use `HasUuids`, `uuidMorphs` for polymorphic keys, and `string` columns paired with PHP backed Enum casts (avoid MySQL-only `ENUM` columns) so migrations behave identically on SQLite `:memory:` and MySQL.
- **Config & security guardrails:** Read environment variables exclusively inside `config/*.php` (never call `env()` in `app/` or `Modules/`). Centralize all SIG Pay domain configuration (`auth`, `s2s`, `payment`, `reconciliation`, `webhook`) in `config/sigpay.php` using the `SIGPAY_*` prefix; reserve `Modules/<Name>/config/config.php` strictly for external module-specific technical settings (e.g., `E2PAY_FIUU_*` in `Vendor`). Whenever any new `env()` variable is introduced, document it in `.env.example` immediately. Route credit card payments strictly through vendor hosted/redirect pages (never accept, log, or store PAN/CVV). Return `secret_key` only once on creation or key rotation.
- **Formatting specifics:** Omit `declare(strict_types=1);` in PHP files and keep `!` adjacent to its operand (`!$user`). Note that Laravel Pint's default preset enables `not_operator_with_successor_space`, which conflicts with `!$var` unless overridden in `pint.json`.
- **Git & local tickets:** NEVER run `git commit` or `git push` without explicit instruction from the user. Local task tickets live in `docs/tickets/` (gitignored).

## Done Criteria

Before reporting work complete:

1. `php artisan test` passes across root `tests/` and all `Modules/*/tests/`.
2. `vendor/bin/pint --test` passes on modified files (or note only the `not_operator_with_successor_space` preset conflict if intentional).
3. Any added or changed endpoint is reflected in [docs/API_CONTRACT.md](./docs/API_CONTRACT.md) and [sig-pay.postman_collection.json](./sig-pay.postman_collection.json).
4. When completing a full module, check off its row (`[x]`, **Done**) in [docs/PRD.md](./docs/PRD.md).
