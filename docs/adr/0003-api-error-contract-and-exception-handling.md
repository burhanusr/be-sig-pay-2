# Unified API Error Contract and Single Exception Path

All API error responses are rendered exclusively through `ApiExceptionHandler` using a single `camelCase` JSON envelope (`status`, `errorCode`, `message`, `timestamp`, `requestId`, plus optional `validationErrors` or `allowedMethods`), and `response()->error()` is removed. Every error carries a mandatory `SCREAMING_SNAKE_CASE` `errorCode` (`VALIDATION_ERROR`, `UNAUTHENTICATED`, `FORBIDDEN`, `NOT_FOUND`, `METHOD_NOT_ALLOWED`, `DUPLICATE_RESOURCE`, `RESOURCE_IN_USE`, `TOO_MANY_REQUESTS`, `HTTP_ERROR`, `INTERNAL_SERVER_ERROR`, or a module-defined `BusinessException` code with `'BUSINESS_ERROR'` fallback) without exposing internal PHP class names (`type`).

## Considered Options

- **Keep `response()->error()` alongside `ApiExceptionHandler`**: Rejected because two error paths drift in envelope keys (`details` vs `validationErrors`) and bypass centralized exception logging and `errorCode` guarantees.
- **Centralized `ErrorCode` enum**: Rejected in favor of decentralized string codes on `BusinessException` per module so modules stay decoupled without editing a central enum for every domain rule.

## Consequences

- `BusinessException` remains the single domain exception class, extended with log-only `$context` (never serialized to HTTP responses) and optional HTTP `$headers` (such as `Retry-After`).
- Unexpected exceptions on inbound `VendorCallback` routes are rendered by `ApiExceptionHandler` with `4xx`/`5xx` HTTP status codes, while successful callbacks continue to return each **Vendor**'s own ACK format.
