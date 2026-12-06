<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Route;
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
}
