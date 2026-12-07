<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Context;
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

    public function test_response_error_macro_returns_standard_envelope(): void
    {
        Route::get('/api/_test/error', fn () => response()->error('Bad input', 400, ['field' => ['invalid']]));

        $response = $this->getJson('/api/_test/error');

        $response->assertStatus(400)
            ->assertHeader('X-Request-Id')
            ->assertJson([
                'type' => 'Error',
                'status' => 400,
                'message' => 'Bad input',
                'details' => ['field' => ['invalid']],
            ]);
    }

    public function test_business_exception_is_rendered_by_api_exception_handler(): void
    {
        Route::get('/api/_test/business-exception', function () {
            throw new BusinessException('Idempotency key conflict.', 409, 'IDEMPOTENCY_CONFLICT');
        });

        $response = $this->getJson('/api/_test/business-exception');

        $response->assertStatus(409)
            ->assertHeader('X-Request-Id')
            ->assertJson([
                'type' => 'BusinessException',
                'status' => 409,
                'message' => 'Idempotency key conflict.',
                'errorCode' => 'IDEMPOTENCY_CONFLICT',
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
}
