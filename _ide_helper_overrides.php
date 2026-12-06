<?php

/**
 * IDE helper overrides — never loaded at runtime.
 *
 * Teaches Intelephense / PHPStan about macros and other runtime-registered
 * methods that static analysis cannot discover on its own.
 *
 * @see \App\Providers\ResponseMacroServiceProvider
 */

namespace Illuminate\Contracts\Routing {

    /**
     * @method \Illuminate\Http\JsonResponse success(mixed $data = null, ?string $message = null, int $status = 200)
     * @method \Illuminate\Http\JsonResponse error(string $message, int $status = 400, array $errors = [])
     */
    interface ResponseFactory {}
}
