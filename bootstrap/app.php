<?php

use App\Exceptions\ApiExceptionHandler;
use App\Exceptions\BusinessException;
use App\Http\Middleware\AssignRequestId;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Modules\Tenant\Http\Middleware\VerifyTenantSignature;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            AssignRequestId::class,
        ]);

        $middleware->alias([
            'tenant.signature' => VerifyTenantSignature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->stopIgnoring(HttpException::class);

        $exceptions->dontReportWhen(function (Throwable $e): bool {
            if ($e instanceof BusinessException) {
                return $e->status < 500;
            }

            if ($e instanceof HttpExceptionInterface) {
                return $e->getStatusCode() < 500;
            }

            if ($e instanceof QueryException) {
                return app(ApiExceptionHandler::class)->isConstraintViolation($e);
            }

            return false;
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*')) {
                return app(ApiExceptionHandler::class)->render($e, $request);
            }
        });
    })->create();
