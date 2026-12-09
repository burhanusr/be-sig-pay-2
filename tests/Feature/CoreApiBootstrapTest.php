<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class CoreApiBootstrapTest extends TestCase
{
    public function test_health_endpoint_returns_ok(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_response_success_macro_returns_standard_envelope_with_request_id(): void
    {
        Route::get('/api/_test/success', fn () => response()->success(['id' => '123'], 'Done', 201));

        $response = $this->getJson('/api/_test/success');

        $response->assertCreated()
            ->assertHeader('X-Request-Id')
            ->assertJson([
                'success' => true,
                'message' => 'Done',
                'data' => ['id' => '123'],
            ]);
    }

    public function test_response_success_macro_preserves_flat_laravel_pagination_and_omits_missing_resource_values(): void
    {
        $resourceClass = new class([]) extends JsonResource
        {
            public function toArray(Request $request): array
            {
                return [
                    'id' => $this->resource['id'],
                    'omitted' => $this->when(false, 'should-not-appear'),
                ];
            }
        };

        Route::get('/api/_test/paginated', function () use ($resourceClass) {
            $paginator = new LengthAwarePaginator(
                [['id' => 'item-1']],
                1,
                15,
                1,
                ['path' => url('/api/_test/paginated')]
            );

            return response()->success($resourceClass::collection($paginator), 'Listed');
        });

        $response = $this->getJson('/api/_test/paginated');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Listed')
            ->assertJsonPath('data.current_page', 1)
            ->assertJsonPath('data.per_page', 15)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', 'item-1')
            ->assertJsonMissingPath('data.meta')
            ->assertJsonMissingPath('data.data.0.omitted')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'current_page',
                    'data',
                    'first_page_url',
                    'from',
                    'last_page',
                    'last_page_url',
                    'links',
                    'next_page_url',
                    'path',
                    'per_page',
                    'prev_page_url',
                    'to',
                    'total',
                ],
            ]);
    }

    public function test_response_error_macro_is_removed(): void
    {
        $this->assertFalse(Response::hasMacro('error'));
    }

    public function test_business_exception_is_rendered_by_api_exception_handler(): void
    {
        Route::get('/api/_test/business-exception', function () {
            throw new BusinessException('Idempotency key conflict.', 409, 'IDEMPOTENCY_CONFLICT');
        });

        $response = $this->getJson('/api/_test/business-exception');

        $response->assertStatus(409)
            ->assertHeader('X-Request-Id')
            ->assertJsonMissingPath('type')
            ->assertJson([
                'status' => 409,
                'errorCode' => 'IDEMPOTENCY_CONFLICT',
                'message' => 'Idempotency key conflict.',
            ])
            ->assertJsonStructure(['status', 'errorCode', 'message', 'timestamp', 'requestId']);
    }

    public function test_business_exception_supports_fallback_error_code_log_context_and_headers(): void
    {
        Route::get('/api/_test/business-exception-extras', function () {
            throw new BusinessException(
                message: 'Rate limit exceeded.',
                status: 429,
                context: ['internalSecret' => 'do-not-leak'],
                headers: ['Retry-After' => '60'],
            );
        });

        $response = $this->getJson('/api/_test/business-exception-extras');

        $response->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertJsonMissingPath('type')
            ->assertJsonMissingPath('context')
            ->assertJsonMissing(['internalSecret' => 'do-not-leak'])
            ->assertJson([
                'status' => 429,
                'errorCode' => 'BUSINESS_ERROR',
                'message' => 'Rate limit exceeded.',
            ]);
    }

    public function test_validation_and_http_exceptions_use_unified_camel_case_envelope(): void
    {
        Route::post('/api/_test/validation', function (Request $request) {
            $request->validate(['email' => ['required', 'email']]);
        });

        $this->postJson('/api/_test/validation', [])
            ->assertStatus(422)
            ->assertJsonMissingPath('type')
            ->assertJsonMissingPath('validation_errors')
            ->assertJson([
                'status' => 422,
                'errorCode' => 'VALIDATION_ERROR',
                'validationErrors' => [
                    ['field' => 'email'],
                ],
            ]);

        $this->getJson('/api/_test/non-existent-route')
            ->assertStatus(404)
            ->assertJsonMissingPath('type')
            ->assertJson([
                'status' => 404,
                'errorCode' => 'NOT_FOUND',
            ]);

        $this->deleteJson('/api/_test/validation')
            ->assertStatus(405)
            ->assertJsonMissingPath('type')
            ->assertJsonMissingPath('allowed_methods')
            ->assertJson([
                'status' => 405,
                'errorCode' => 'METHOD_NOT_ALLOWED',
            ])
            ->assertJsonStructure(['allowedMethods']);

        Route::get('/api/_test/too-many', function () {
            abort(429, 'Too many requests.');
        });

        $this->getJson('/api/_test/too-many')
            ->assertStatus(429)
            ->assertJsonMissingPath('type')
            ->assertJson([
                'status' => 429,
                'errorCode' => 'TOO_MANY_REQUESTS',
            ]);

        Route::get('/api/_test/unhandled', function () {
            throw new \RuntimeException('Boom');
        });

        $this->getJson('/api/_test/unhandled')
            ->assertStatus(500)
            ->assertJsonMissingPath('type')
            ->assertJson([
                'status' => 500,
                'errorCode' => 'INTERNAL_SERVER_ERROR',
            ]);
    }

    public function test_gateway_webhook_unexpected_error_is_rendered_by_api_exception_handler(): void
    {
        Route::post('/api/v1/gateways/mock-gateway/webhook', function () {
            throw new \RuntimeException('Unexpected gateway payload failure');
        });

        $this->postJson('/api/v1/gateways/mock-gateway/webhook', ['raw' => 'data'])
            ->assertStatus(500)
            ->assertJsonMissingPath('type')
            ->assertJson([
                'status' => 500,
                'errorCode' => 'INTERNAL_SERVER_ERROR',
            ]);
    }

    public function test_request_without_x_request_id_generates_uuid_and_sets_log_context(): void
    {
        $capturedContextRequestId = null;

        Route::middleware('api')->get('/api/_test/context-check', function () use (&$capturedContextRequestId) {
            $capturedContextRequestId = Context::get('requestId');

            return response()->success(['ok' => true]);
        });

        $response = $this->getJson('/api/_test/context-check');

        $response->assertOk();
        $headerRequestId = $response->headers->get('X-Request-Id');

        $this->assertNotNull($headerRequestId);
        $this->assertTrue(Str::isUuid($headerRequestId));
        $this->assertSame($headerRequestId, $capturedContextRequestId);
    }

    public function test_valid_x_request_id_header_is_preserved_across_success_and_error_responses(): void
    {
        $validId = 'client_req-123_ABC';

        Route::middleware('api')->get('/api/_test/valid-id-success', fn () => response()->success(['ok' => true]));
        Route::middleware('api')->get('/api/_test/valid-id-exception', function () {
            throw new BusinessException('Conflict', 409, 'CONFLICT');
        });

        $successResponse = $this->withHeader('X-Request-Id', $validId)
            ->getJson('/api/_test/valid-id-success');

        $successResponse->assertOk()
            ->assertHeader('X-Request-Id', $validId);

        $errorResponse = $this->withHeader('X-Request-Id', $validId)
            ->getJson('/api/_test/valid-id-exception');

        $errorResponse->assertStatus(409)
            ->assertHeader('X-Request-Id', $validId)
            ->assertJsonPath('requestId', $validId);
    }

    public function test_invalid_x_request_id_headers_are_replaced_with_new_uuid(): void
    {
        Route::middleware('api')->get('/api/_test/invalid-id', fn () => response()->success(['ok' => true]));

        $invalidValues = [
            '',
            str_repeat('a', 129),
            "bad\nvalue",
            'bad value with spaces',
            'bad/value$chars',
        ];

        foreach ($invalidValues as $invalidValue) {
            $response = $this->withHeader('X-Request-Id', $invalidValue)
                ->getJson('/api/_test/invalid-id');

            $response->assertOk();
            $headerRequestId = $response->headers->get('X-Request-Id');

            $this->assertNotSame($invalidValue, $headerRequestId);
            $this->assertTrue(Str::isUuid((string) $headerRequestId));
        }
    }

    public function test_debug_info_is_only_exposed_when_debug_is_enabled_in_local_or_testing_environments(): void
    {
        Route::get('/api/_test/debug-gating', function () {
            throw new \RuntimeException('Sensitive internal failure');
        });

        // Default PHPUnit environment: testing + APP_DEBUG=false -> debug omitted
        $this->getJson('/api/_test/debug-gating')
            ->assertStatus(500)
            ->assertJsonMissingPath('debug');

        // local + debug=true -> debug included
        app()->detectEnvironment(fn () => 'local');
        config(['app.debug' => true]);
        $this->getJson('/api/_test/debug-gating')
            ->assertStatus(500)
            ->assertJsonStructure(['debug' => ['exception', 'message', 'file', 'line', 'trace']]);

        // testing + debug=true -> debug included
        app()->detectEnvironment(fn () => 'testing');
        config(['app.debug' => true]);
        $this->getJson('/api/_test/debug-gating')
            ->assertStatus(500)
            ->assertJsonStructure(['debug' => ['exception', 'message', 'file', 'line', 'trace']]);

        // testing + debug=false -> debug omitted
        app()->detectEnvironment(fn () => 'testing');
        config(['app.debug' => false]);
        $this->getJson('/api/_test/debug-gating')
            ->assertStatus(500)
            ->assertJsonMissingPath('debug');

        // staging & production + debug=true -> debug omitted (fail-closed)
        foreach (['staging', 'production'] as $env) {
            app()->detectEnvironment(fn () => $env);
            config(['app.debug' => true]);
            $this->getJson('/api/_test/debug-gating')
                ->assertStatus(500)
                ->assertJsonMissingPath('debug');
        }
    }
}
