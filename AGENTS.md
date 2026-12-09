# `be-sig-pay-2` Agent Guidelines

Laravel 13 modular monolith (`nwidart/laravel-modules`) serving as PT Saraswanti Indo Genetech's centralized payment gateway hub across five modules: `Modules/{Auth,Gateway,Tenant,Payment,Webhook}`.

## Document Pointers

Load the matching document before editing its area:

- **Scope & module progress** → [docs/PRD.md](./docs/PRD.md) (Phase 1 boundaries, module tracker, release criteria).
- **Domain vocabulary** → [docs/GLOSSARY.md](./docs/GLOSSARY.md) (canonical names for models, tables, routes, and `_Avoid_` list).
- **PHP conventions** → [docs/CODE_STYLE.md](./docs/CODE_STYLE.md) (layering, `$dto`, casing, UUIDs, security hygiene).
- **Schema, flows, & state machines** → [docs/ARCHITECTURE.md](./docs/ARCHITECTURE.md) (module boundaries, ER diagram, checkout/webhook/reconciliation flows).
- **HTTP contracts & RBAC** → [docs/API_CONTRACT.md](./docs/API_CONTRACT.md) and [sig-pay.postman_collection.json](./sig-pay.postman_collection.json).
- **E2Pay protocol** → [docs/gateway/E2PAY.md](./docs/gateway/E2PAY.md) (hosts, MD5/HMAC formulas, Direct Server 1.4.0, Hosted CC, IPN ACK, requery, void).
- **Architectural trade-offs** → [docs/adr/](./docs/adr/) (server-managed gateways, gateway-owned channels, `Payment`/`PaymentAttempt`, mutable `Tenant` snapshots, backend redirect proxy).
- **Module specifications** → [docs/spec/](./docs/spec/) (`auth`, `gateway`, `tenant`, `payment`, `webhook`).

## Always-On Invariants

- **Repo rules override skills:** Follow every invariant here and in `docs/` over any skill instruction. Run `git commit` or `git push` only when explicitly instructed by the user.
- **Minimalist modular monolith:** Inject concrete Services across modules; reserve interfaces for real multi-implementation seams (`PaymentGatewayAdapterInterface`). Perform cross-module writes through the owning module's Service; use standard Eloquent `belongsTo`/eager loading for read display.
- **Flat modules & versioned routes:** Keep module directories flat (no `V1/` folders) and declare `Route::prefix('v1/...')` inside each module's `routes/api.php`.
- **SQLite / MySQL parity:** Use UUID PKs (`HasUuids`), `uuidMorphs`, and `string` columns cast to PHP backed Enums instead of MySQL-only `ENUM` columns.
- **Config & secret hygiene:** Read `env()` exclusively inside `config/*.php` and document every new variable in `.env.example`. Centralize domain settings (`SIGPAY_*`) in `config/sigpay.php` and gateway credentials (`E2PAY_DEFAULT_SANDBOX_*`, `E2PAY_DEFAULT_PRODUCTION_*`) in `Modules/Gateway/config/config.php` — never store gateway credentials in DB or return them via HTTP. Return Tenant `secretKey` only once on create or key rotation. Route `CREDIT_CARD` exclusively through gateway hosted pages (never accept, log, or store PAN/CVV).
- **PHP formatting:** Omit `declare(strict_types=1);` and keep `!` adjacent to its operand (`!$tenant`).

## Done Criteria

Before reporting implementation work complete, verify every item:

1. `php artisan test` passes across root `tests/` and all `Modules/*/tests/`.
2. `vendor/bin/pint --test` passes on modified files (note only Pint's `not_operator_with_successor_space` preset conflict if intentional).
3. Every added or changed endpoint is updated in [docs/API_CONTRACT.md](./docs/API_CONTRACT.md) and [sig-pay.postman_collection.json](./sig-pay.postman_collection.json).
4. Completed modules are checked off (`[x]`, **Done**) in [docs/PRD.md](./docs/PRD.md).
