<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ApiExceptionHandlerTest extends TestCase
{
    public function test_sqlite_unique_constraint_violation_returns_409_duplicate_resource(): void
    {
        Schema::create('test_unique_items', function ($table) {
            $table->id();
            $table->string('code')->unique();
        });

        DB::table('test_unique_items')->insert(['code' => 'ABC']);

        Route::post('/api/_test/sqlite-unique', function () {
            DB::table('test_unique_items')->insert(['code' => 'ABC']);
        });

        $this->postJson('/api/_test/sqlite-unique')
            ->assertStatus(409)
            ->assertJson([
                'status' => 409,
                'errorCode' => 'DUPLICATE_RESOURCE',
            ]);
    }

    public function test_sqlite_foreign_key_constraint_violation_returns_409_resource_in_use(): void
    {
        DB::statement('PRAGMA foreign_keys = ON');

        Schema::create('test_parents', function ($table) {
            $table->id();
        });

        Schema::create('test_children', function ($table) {
            $table->id();
            $table->foreignId('parent_id')->constrained('test_parents');
        });

        $parentId = DB::table('test_parents')->insertGetId([]);
        DB::table('test_children')->insert(['parent_id' => $parentId]);

        Route::delete('/api/_test/sqlite-fk/{id}', function (int $id) {
            DB::table('test_parents')->where('id', $id)->delete();
        });

        $this->deleteJson("/api/_test/sqlite-fk/{$parentId}")
            ->assertStatus(409)
            ->assertJson([
                'status' => 409,
                'errorCode' => 'RESOURCE_IN_USE',
            ]);
    }

    public function test_mysql_and_pgsql_constraint_codes_map_to_409_and_non_constraint_maps_to_500(): void
    {
        $cases = [
            ['23000', 1062, 'Duplicate entry', 409, 'DUPLICATE_RESOURCE'],
            ['23000', 1451, 'Cannot delete or update a parent row', 409, 'RESOURCE_IN_USE'],
            ['23000', 1452, 'Cannot add or update a child row', 409, 'RESOURCE_IN_USE'],
            ['23505', 7, 'duplicate key value violates unique constraint', 409, 'DUPLICATE_RESOURCE'],
            ['23503', 7, 'update or delete on table violates foreign key constraint', 409, 'RESOURCE_IN_USE'],
            ['42S02', 1146, "Table 'db.missing' doesn't exist", 500, 'INTERNAL_SERVER_ERROR'],
        ];

        foreach ($cases as $index => [$sqlState, $driverCode, $driverMessage, $expectedStatus, $expectedErrorCode]) {
            Route::get("/api/_test/db-error-{$index}", function () use ($sqlState, $driverCode, $driverMessage) {
                $pdoException = new PDOException($driverMessage);
                $pdoException->errorInfo = [$sqlState, $driverCode, $driverMessage];

                throw new QueryException('mysql', 'SELECT 1', [], $pdoException);
            });

            $response = $this->getJson("/api/_test/db-error-{$index}");

            $response->assertStatus($expectedStatus)
                ->assertJson([
                    'status' => $expectedStatus,
                    'errorCode' => $expectedErrorCode,
                ]);

            if ($expectedStatus === 500) {
                $this->assertStringNotContainsString($driverMessage, $response->json('message'));
            }
        }
    }

    public function test_unique_constraint_violation_exception_always_maps_to_409_duplicate_resource(): void
    {
        Route::get('/api/_test/unique-exception', function () {
            $pdoException = new PDOException('Duplicate entry');
            $pdoException->errorInfo = ['23000', 19, 'UNIQUE constraint failed: users.email'];

            throw new UniqueConstraintViolationException('sqlite', 'INSERT INTO users', [], $pdoException);
        });

        $this->getJson('/api/_test/unique-exception')
            ->assertStatus(409)
            ->assertJson([
                'status' => 409,
                'errorCode' => 'DUPLICATE_RESOURCE',
            ]);
    }

    public function test_http_exception_headers_are_forwarded_without_overwriting_request_id(): void
    {
        Route::get('/api/_test/throttle-headers', function () {
            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'Retry-After' => '30',
                'X-RateLimit-Limit' => '60',
                'X-RateLimit-Remaining' => '0',
                'X-Request-Id' => 'spoofed-id',
            ]);
        });

        $response = $this->withHeaders(['X-Request-Id' => 'real-request-id'])
            ->getJson('/api/_test/throttle-headers');

        $response->assertStatus(429)
            ->assertHeader('Retry-After', '30')
            ->assertHeader('X-RateLimit-Limit', '60')
            ->assertHeader('X-RateLimit-Remaining', '0')
            ->assertHeader('X-Request-Id', 'real-request-id');
    }

    public function test_method_not_allowed_forwards_allow_header(): void
    {
        Route::get('/api/_test/only-get', fn () => response()->success());

        $this->postJson('/api/_test/only-get')
            ->assertStatus(405)
            ->assertHeader('Allow', 'GET, HEAD');
    }

    public function test_business_exception_headers_do_not_overwrite_request_id(): void
    {
        Route::get('/api/_test/business-headers', function () {
            throw new BusinessException(
                message: 'Custom error.',
                status: 400,
                errorCode: 'CUSTOM_ERROR',
                headers: [
                    'X-Custom-Header' => 'value',
                    'X-Request-Id' => 'spoofed-id',
                ],
            );
        });

        $this->withHeaders(['X-Request-Id' => 'real-request-id'])
            ->getJson('/api/_test/business-headers')
            ->assertStatus(400)
            ->assertHeader('X-Custom-Header', 'value')
            ->assertHeader('X-Request-Id', 'real-request-id');
    }

    public function test_http_exception_5xx_masks_raw_message_when_debug_is_off(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config()->set('app.debug', false);

        Route::get('/api/_test/service-unavailable', function () {
            abort(503, 'Redis connection failed at 10.0.0.42:6379');
        });

        $response = $this->getJson('/api/_test/service-unavailable');

        $response->assertStatus(503)
            ->assertJsonMissingPath('debug')
            ->assertJson([
                'status' => 503,
                'errorCode' => 'HTTP_ERROR',
                'message' => 'An unexpected error occurred. Please try again later.',
            ]);

        $this->assertStringNotContainsString('10.0.0.42', $response->json('message'));
    }

    public function test_not_found_response_strips_raw_query_string(): void
    {
        $response = $this->getJson('/api/_test/missing-endpoint?token=secret-value&foo=bar');

        $response->assertStatus(404)
            ->assertJson([
                'status' => 404,
                'errorCode' => 'NOT_FOUND',
                'message' => "The requested endpoint '/api/_test/missing-endpoint' was not found.",
            ]);

        $this->assertStringNotContainsString('secret-value', $response->json('message'));
        $this->assertStringNotContainsString('foo=bar', $response->json('message'));
    }

    #[DataProvider('serverErrorProvider')]
    public function test_5xx_exceptions_are_reported_once_at_error_level_without_double_logging(
        string $uri,
        int $expectedStatus,
        callable $thrower
    ): void {
        Route::get($uri, $thrower);

        Log::spy();

        $this->getJson($uri)->assertStatus($expectedStatus);

        Log::shouldHaveReceived('error')->once();
        Log::shouldNotHaveReceived('warning');
    }

    /**
     * @return array<string, array{string, int, callable}>
     */
    public static function serverErrorProvider(): array
    {
        return [
            'business 502' => [
                '/api/_test/log-500-business',
                502,
                fn () => throw new BusinessException('Upstream down', 502, 'UPSTREAM_DOWN'),
            ],
            'non-constraint query 500' => [
                '/api/_test/log-500-query',
                500,
                function () {
                    $pdo = new PDOException("Table 'db.missing' doesn't exist");
                    $pdo->errorInfo = ['42S02', 1146, "Table 'db.missing' doesn't exist"];

                    throw new QueryException('mysql', 'SELECT 1', [], $pdo);
                },
            ],
            'http 503' => [
                '/api/_test/log-500-http',
                503,
                fn () => abort(503, 'Service down'),
            ],
            'unexpected runtime 500' => [
                '/api/_test/log-500-generic',
                500,
                fn () => throw new RuntimeException('Unexpected boom'),
            ],
        ];
    }

    public function test_noisy_4xx_exceptions_write_no_application_logs(): void
    {
        Route::post('/api/_test/log-422', function (Request $request) {
            $request->validate(['name' => ['required', 'string']]);
        });
        Route::get('/api/_test/log-404-model', function () {
            throw new ModelNotFoundException;
        });
        Route::get('/api/_test/log-405', function () {
            return response()->json(['ok' => true]);
        });

        foreach ([
            ['POST', '/api/_test/log-422', 422],
            ['GET', '/api/_test/log-404-route', 404],
            ['GET', '/api/_test/log-404-model', 404],
            ['POST', '/api/_test/log-405', 405],
        ] as [$method, $uri, $expectedStatus]) {
            Log::spy();

            $this->json($method, $uri)->assertStatus($expectedStatus);

            Log::shouldNotHaveReceived('error');
            Log::shouldNotHaveReceived('warning');
        }
    }

    #[DataProvider('selected4xxProvider')]
    public function test_selected_4xx_exceptions_log_lightweight_warning_without_trace_or_query_string(
        string $method,
        string $routePath,
        string $requestUri,
        int $expectedStatus,
        string $expectedErrorCode,
        array $expectedExtra,
        callable $thrower
    ): void {
        Route::match([$method], $routePath, $thrower);

        Log::spy();

        $this->json($method, $requestUri, ['secretBody' => 'should-not-log'])
            ->assertStatus($expectedStatus);

        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context) use ($method, $expectedStatus, $expectedErrorCode, $routePath, $expectedExtra): bool {
                $this->assertSame($expectedErrorCode, $context['errorCode'] ?? null);
                $this->assertSame($expectedStatus, $context['status'] ?? null);
                $this->assertSame($method, $context['method'] ?? null);
                $this->assertSame($routePath, $context['path'] ?? null);
                $this->assertArrayNotHasKey('trace', $context);
                $this->assertArrayNotHasKey('exception', $context);
                $this->assertArrayNotHasKey('url', $context);
                $this->assertStringNotContainsString('secret', json_encode($context));
                $this->assertStringNotContainsString('token=abc', json_encode($context));

                foreach ($expectedExtra as $key => $value) {
                    $this->assertSame($value, $context[$key] ?? null);
                }

                return true;
            });
    }

    /**
     * @return array<string, array{string, string, string, int, string, array<string, mixed>, callable}>
     */
    public static function selected4xxProvider(): array
    {
        return [
            'business 422' => [
                'POST',
                '/api/_test/log-4xx-business',
                '/api/_test/log-4xx-business?secret=top-secret',
                422,
                'INSUFFICIENT_BALANCE',
                ['tenantCode' => 'TENANT_A'],
                fn () => throw new BusinessException(
                    'Insufficient balance',
                    422,
                    'INSUFFICIENT_BALANCE',
                    ['tenantCode' => 'TENANT_A']
                ),
            ],
            'unauthenticated 401' => [
                'GET',
                '/api/_test/log-401',
                '/api/_test/log-401?token=abc',
                401,
                'UNAUTHENTICATED',
                [],
                fn () => throw new AuthenticationException,
            ],
            'forbidden 403' => [
                'GET',
                '/api/_test/log-403',
                '/api/_test/log-403?token=abc',
                403,
                'FORBIDDEN',
                [],
                fn () => throw new AuthorizationException,
            ],
            'constraint 409' => [
                'GET',
                '/api/_test/log-409',
                '/api/_test/log-409?token=abc',
                409,
                'DUPLICATE_RESOURCE',
                [],
                function () {
                    $pdo = new PDOException('Duplicate entry');
                    $pdo->errorInfo = ['23000', 1062, 'Duplicate entry'];

                    throw new QueryException('mysql', 'INSERT INTO x VALUES (1)', [], $pdo);
                },
            ],
            'throttle 429' => [
                'GET',
                '/api/_test/log-429',
                '/api/_test/log-429?token=abc',
                429,
                'TOO_MANY_REQUESTS',
                [],
                fn () => throw new ThrottleRequestsException('Too Many Attempts.'),
            ],
        ];
    }
}
