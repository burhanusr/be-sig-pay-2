<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PDOException;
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
}
