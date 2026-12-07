<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Turns any exception thrown during an API request into one predictable
 * JSON shape, so the frontend always receives the same structure:
 *
 *   {
 *     "status": 422,                    // HTTP status code
 *     "errorCode": "VALIDATION_ERROR",  // machine-readable SCREAMING_SNAKE_CASE code
 *     "message": "The provided data is invalid.",
 *     "timestamp": "2026-09-22T10:30:00+00:00",
 *     "requestId": "0192f5a0-7b1c-7a3e-9d44-2f8c5b7e1a10",
 *     "validationErrors": [ ... ],      // optional, per-handler extras
 *     "debug": { ... }                  // only outside production
 *   }
 */
class ApiExceptionHandler
{
    /**
     * Maps an exception type to the method that renders it.
     *
     * Matching is done with `instanceof` from top to bottom, and the first
     * match wins.
     *
     * @var array<class-string, string>
     */
    public static array $handlers = [
        BusinessException::class => 'handleBusinessException',
        AuthenticationException::class => 'handleAuthenticationException',
        AuthorizationException::class => 'handleAuthorizationException',
        AccessDeniedHttpException::class => 'handleAuthorizationException',
        ValidationException::class => 'handleValidationException',
        ModelNotFoundException::class => 'handleNotFoundException',
        NotFoundHttpException::class => 'handleNotFoundException',
        MethodNotAllowedHttpException::class => 'handleMethodNotAllowedException',
        QueryException::class => 'handleQueryException',
        HttpExceptionInterface::class => 'handleHttpException',
    ];

    /**
     * Database error codes we translate into friendly messages.
     * MySQL: 1451/1452 (FK), 1062 (Duplicate).
     * PostgreSQL SQLSTATE: 23503 (FK), 23505 (Duplicate).
     * SQLite: SQLSTATE 23000 / code 19 (distinguished by constraint message).
     */
    private const MYSQL_FOREIGN_KEY_PARENT = 1451;

    private const MYSQL_FOREIGN_KEY_CHILD = 1452;

    private const MYSQL_DUPLICATE = 1062;

    private const PGSQL_FOREIGN_KEY = '23503';

    private const PGSQL_DUPLICATE = '23505';

    private const SQLITE_CONSTRAINT = 19;

    // ---------------------------------------------------------------------
    // Entry point
    // ---------------------------------------------------------------------

    /**
     * Find the right handler for this exception and render it.
     */
    public function render(Throwable $e, Request $request): JsonResponse
    {
        foreach (self::$handlers as $exceptionType => $handlerMethod) {
            if ($e instanceof $exceptionType) {
                return $this->{$handlerMethod}($e, $request);
            }
        }

        return $this->handleGeneric($e, $request);
    }

    // ---------------------------------------------------------------------
    // Handlers (one per kind of failure)
    // ---------------------------------------------------------------------

    public function handleBusinessException(BusinessException $e, Request $request): JsonResponse
    {
        $errorCode = $e->errorCode ?: 'BUSINESS_ERROR';

        if ($e->status < Response::HTTP_INTERNAL_SERVER_ERROR) {
            $this->logWarning($request, 'Business rule violation', $errorCode, $e->status, $e->context);
        }

        return $this->respond($e, $e->status, $errorCode, $e->getMessage(), [], $e->headers);
    }

    /**
     * Not logged in, or the token is missing/expired.
     */
    public function handleAuthenticationException(AuthenticationException $e, Request $request): JsonResponse
    {
        $this->logWarning($request, 'Authentication failed', 'UNAUTHENTICATED', Response::HTTP_UNAUTHORIZED);

        return $this->respond(
            $e,
            Response::HTTP_UNAUTHORIZED,
            'UNAUTHENTICATED',
            'Authentication required. Please provide valid credentials.'
        );
    }

    /**
     * Logged in, but not allowed to do this.
     */
    public function handleAuthorizationException(
        AuthorizationException|AccessDeniedHttpException $e,
        Request $request
    ): JsonResponse {
        $this->logWarning($request, 'Authorization failed', 'FORBIDDEN', Response::HTTP_FORBIDDEN);

        return $this->respond(
            $e,
            Response::HTTP_FORBIDDEN,
            'FORBIDDEN',
            'You do not have permission to perform this action.'
        );
    }

    /**
     * Form/request validation failed. Flatten Laravel's grouped errors
     * into a simple list of { field, message } so the frontend can loop once.
     */
    public function handleValidationException(ValidationException $e, Request $request): JsonResponse
    {
        $validationErrors = $this->flattenValidationErrors($e);

        return $this->respond(
            $e,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'VALIDATION_ERROR',
            $e->getMessage() ?: 'The provided data is invalid.',
            ['validationErrors' => $validationErrors]
        );
    }

    /**
     * A model lookup missed, or the URL matched no route.
     */
    public function handleNotFoundException(
        ModelNotFoundException|NotFoundHttpException $e,
        Request $request
    ): JsonResponse {
        $message = $e instanceof ModelNotFoundException
            ? 'The requested resource was not found.'
            : "The requested endpoint '{$request->getPathInfo()}' was not found.";

        return $this->respond($e, Response::HTTP_NOT_FOUND, 'NOT_FOUND', $message);
    }

    /**
     * Right URL, wrong HTTP verb (e.g. POST to a GET-only route).
     */
    public function handleMethodNotAllowedException(MethodNotAllowedHttpException $e, Request $request): JsonResponse
    {
        return $this->respond(
            $e,
            Response::HTTP_METHOD_NOT_ALLOWED,
            'METHOD_NOT_ALLOWED',
            "The {$request->method()} method is not allowed for this endpoint.",
            ['allowedMethods' => $e->getHeaders()['Allow'] ?? 'Unknown'],
            $e->getHeaders()
        );
    }

    /**
     * Any other HTTP-aware exception keeps its own status code.
     */
    public function handleHttpException(HttpExceptionInterface $e, Request $request): JsonResponse
    {
        $status = $e->getStatusCode();
        $errorCode = $status === Response::HTTP_TOO_MANY_REQUESTS ? 'TOO_MANY_REQUESTS' : 'HTTP_ERROR';

        if ($status < Response::HTTP_INTERNAL_SERVER_ERROR) {
            $this->logWarning($request, 'HTTP exception occurred', $errorCode, $status);
        }

        $message = $status >= Response::HTTP_INTERNAL_SERVER_ERROR && !$this->shouldExposeDebugInfo()
            ? 'An unexpected error occurred. Please try again later.'
            : ($e->getMessage() !== '' ? $e->getMessage() : 'An HTTP error occurred.');

        return $this->respond(
            $e,
            $status,
            $errorCode,
            $message,
            [],
            $e->getHeaders()
        );
    }

    public function isConstraintViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;
        $driverMessage = (string) ($e->errorInfo[2] ?? $e->getMessage());

        $isSqliteConstraint = $sqlState === '23000' && (int) $driverCode === self::SQLITE_CONSTRAINT;

        $isDuplicate = $e instanceof UniqueConstraintViolationException
            || $driverCode === self::MYSQL_DUPLICATE
            || $sqlState === self::PGSQL_DUPLICATE
            || ($isSqliteConstraint && str_contains($driverMessage, 'UNIQUE constraint failed'));

        $isForeignKey = in_array($driverCode, [self::MYSQL_FOREIGN_KEY_PARENT, self::MYSQL_FOREIGN_KEY_CHILD], true)
            || $sqlState === self::PGSQL_FOREIGN_KEY
            || ($isSqliteConstraint && str_contains($driverMessage, 'FOREIGN KEY constraint failed'));

        return $isDuplicate || $isForeignKey;
    }

    /**
     * Database failure. Translate constraint violations into a 409,
     * and treat everything else as a 500.
     */
    public function handleQueryException(QueryException $e, Request $request): JsonResponse
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;
        $driverMessage = (string) ($e->errorInfo[2] ?? $e->getMessage());

        $isSqliteConstraint = $sqlState === '23000' && (int) $driverCode === self::SQLITE_CONSTRAINT;

        $isDuplicate = $e instanceof UniqueConstraintViolationException
            || $driverCode === self::MYSQL_DUPLICATE
            || $sqlState === self::PGSQL_DUPLICATE
            || ($isSqliteConstraint && str_contains($driverMessage, 'UNIQUE constraint failed'));

        $isForeignKey = in_array($driverCode, [self::MYSQL_FOREIGN_KEY_PARENT, self::MYSQL_FOREIGN_KEY_CHILD], true)
            || $sqlState === self::PGSQL_FOREIGN_KEY
            || ($isSqliteConstraint && str_contains($driverMessage, 'FOREIGN KEY constraint failed'));

        [$status, $errorCode, $message] = match (true) {
            $isForeignKey => [
                Response::HTTP_CONFLICT,
                'RESOURCE_IN_USE',
                'Cannot delete or modify this resource because it is referenced by other records.',
            ],
            $isDuplicate => [
                Response::HTTP_CONFLICT,
                'DUPLICATE_RESOURCE',
                'A record with this information already exists.',
            ],
            default => [
                Response::HTTP_INTERNAL_SERVER_ERROR,
                'INTERNAL_SERVER_ERROR',
                'A database error occurred. Please try again later.',
            ],
        };

        if ($status < Response::HTTP_INTERNAL_SERVER_ERROR) {
            $this->logWarning($request, 'Database constraint violation', $errorCode, $status);
        }

        return $this->respond($e, $status, $errorCode, $message);
    }

    /**
     * Catch-all for anything we didn't explicitly map: always a safe 500.
     */
    public function handleGeneric(Throwable $e, Request $request): JsonResponse
    {
        return $this->respond(
            $e,
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'INTERNAL_SERVER_ERROR',
            'An unexpected error occurred. Please try again later.'
        );
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Build the JSON envelope every handler returns.
     *
     * @param  array<string, mixed>  $extra  Handler-specific fields to merge in.
     * @param  array<string, string>  $headers  Optional HTTP headers to include in the response.
     */
    private function respond(
        Throwable $e,
        int $status,
        string $errorCode,
        string $message,
        array $extra = [],
        array $headers = [],
    ): JsonResponse {
        $requestId = Context::get('requestId') ?? $this->request()->header('X-Request-Id') ?? '';

        $error = [
            'status' => $status,
            'errorCode' => $errorCode,
            'message' => $message,
            'timestamp' => now()->toISOString(),
            'requestId' => $requestId,
            ...$extra,
        ];

        if ($this->shouldExposeDebugInfo()) {
            $error['debug'] = $this->buildDebugInfo($e);
        }

        return response()->json($error, $status, [
            ...$headers,
            'X-Request-Id' => $requestId,
        ]);
    }

    /**
     * Turn Laravel's { field: [messages] } into a flat list of { field, message }.
     *
     * @return list<array{field: string, message: string}>
     */
    private function flattenValidationErrors(ValidationException $e): array
    {
        $flattened = [];

        foreach ($e->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $flattened[] = [
                    'field' => $field,
                    'message' => $message,
                ];
            }
        }

        return $flattened;
    }

    /**
     * Developer-only details, shown outside production.
     *
     * @return array<string, mixed>
     */
    private function buildDebugInfo(Throwable $e): array
    {
        return [
            'exception' => get_class($e),
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => explode("\n", $e->getTraceAsString()),
        ];
    }

    /**
     * Only expose stack traces and raw messages when debug is enabled in local or testing.
     */
    private function shouldExposeDebugInfo(): bool
    {
        return config('app.debug') && app()->environment('local', 'testing');
    }

    /**
     * Write a lightweight warning log for selected 4xx responses without
     * stack traces, query strings, request bodies, or credentials.
     *
     * @param  array<string, mixed>  $context  Extra fields to attach to the log entry.
     */
    private function logWarning(
        Request $request,
        string $summary,
        string $errorCode,
        int $status,
        array $context = []
    ): void {
        Log::warning($summary, [
            'errorCode' => $errorCode,
            'status' => $status,
            'method' => $request->method(),
            'path' => $request->getPathInfo(),
            ...$context,
        ]);
    }

    /**
     * The current request, resolved from the container.
     */
    private function request(): Request
    {
        return request();
    }
}
