<?php

namespace App\Providers;

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\ServiceProvider;

/**
 * Registers response()->success() and
 * response()->error() macros used as the final step of the request flow:
 *
 *   Service ? Resource ? response()->success()
 */
class ResponseMacroServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        /**
         * Wrap any payload in the standard success envelope.
         *
         * Three cases for $data:
         *
         * 1. ResourceCollection wrapping a LengthAwarePaginator
         *    ? produces ApiPaginated<T>:
         *    {
         *      "success": true,
         *      "message": "...",
         *      "data": {
         *        "current_page": 1,
         *        "data": [ ...transformed items... ],
         *        "first_page_url": "...",
         *        "from": 1,
         *        "last_page": 5,
         *        "last_page_url": "...",
         *        "links": [ { url, label, active }, ... ],
         *        "next_page_url": "...",
         *        "path": "...",
         *        "per_page": 15,
         *        "prev_page_url": null,
         *        "to": 15,
         *        "total": 73
         *      }
         *    }
         *
         * 2. Single JsonResource
         *    ? produces ApiData<T>:
         *    { "success": true, "message": "...", "data": { ...resource... } }
         *
         * 3. Plain array / scalar / null
         *    ? passed through as-is.
         *
         * @param  mixed  $data
         * @param  string|null  $message
         * @param  int  $status
         */
        Response::macro('success', function (mixed $data = null, ?string $message = null, int $status = 200): JsonResponse {
            $requestId = Context::get('requestId') ?? request()->header('X-Request-Id') ?? '';

            $payload = ['success' => true];

            if ($message !== null) {
                $payload['message'] = $message;
            }

            if ($data !== null) {
                $payload['data'] = resolveResponseData($data);
            }

            return Response::json($payload, $status, [
                'X-Request-Id' => $requestId,
            ]);
        });

        /**
         * Standard error envelope — mirrors the shape from ApiExceptionHandler
         * so the client always gets the same structure regardless of whether
         * the error came from an exception or explicit controller code.
         *
         * @param  array<string, mixed>  $errors
         */
        Response::macro('error', function (string $message, int $status = 400, array $errors = []): JsonResponse {
            $requestId = Context::get('requestId') ?? request()->header('X-Request-Id') ?? '';

            $error = [
                'type' => 'Error',
                'status' => $status,
                'message' => $message,
                'timestamp' => now()->toISOString(),
                'requestId' => $requestId,
            ];

            if ($errors !== []) {
                $error['details'] = $errors;
            }

            return Response::json($error, $status, [
                'X-Request-Id' => $requestId,
            ]);
        });
    }
}

/**
 * Resolve a response data value into its final array representation.
 */
function resolveResponseData(mixed $data): mixed
{
    if ($data instanceof ResourceCollection) {
        $source = $data->resource;
        $request = request();

        if ($source instanceof Paginator && $source instanceof Arrayable) {
            $items = $data->collection
                ->map(function ($item) use ($request) {
                    if ($item instanceof JsonResource) {
                        return $item->toArray($request);
                    }
                    if ($item instanceof Arrayable) {
                        return $item->toArray();
                    }
                    if (is_object($item) && method_exists($item, 'toArray')) {
                        return $item->toArray();
                    }

                    return $item;
                })
                ->values()
                ->all();

            $paginated = $source->toArray();
            $paginated['data'] = $items;

            return $paginated;
        }

        return $data->collection
            ->map(function ($item) use ($request) {
                if ($item instanceof JsonResource) {
                    return $item->toArray($request);
                }
                if ($item instanceof Arrayable) {
                    return $item->toArray();
                }
                if (is_object($item) && method_exists($item, 'toArray')) {
                    return $item->toArray();
                }

                return $item;
            })
            ->values()
            ->all();
    }

    if ($data instanceof JsonResource) {
        return $data->toArray(request());
    }

    return $data;
}
