<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

abstract class ApiController extends Controller
{
    /**
     * Standard success envelope: { success, message, data, meta? }.
     */
    protected function respond($data, string $message = 'OK', int $status = 200, array $meta = []): JsonResponse
    {
        $payload = [
            'success' => true,
            'message' => $message,
            'data' => $data,
        ];

        if (! empty($meta)) {
            $payload['meta'] = $meta;
        }

        return response()->json($payload, $status);
    }

    protected function respondResource(JsonResource $resource, string $message = 'OK', int $status = 200, array $meta = []): JsonResponse
    {
        return $this->respond($resource->resolve(request()), $message, $status, $meta);
    }

    /**
     * @param  class-string<JsonResource>  $resourceClass
     */
    protected function respondPaginated(LengthAwarePaginator $paginator, string $resourceClass, string $message = 'OK', array $extraMeta = []): JsonResponse
    {
        $data = $resourceClass::collection($paginator->getCollection())->resolve(request());

        return $this->respond($data, $message, 200, array_merge([
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ], $extraMeta));
    }

    /**
     * Reads and clamps the per_page query parameter (default 15, max 100).
     */
    protected function perPage(Request $request, int $default = 15, int $max = 100): int
    {
        $perPage = (int) $request->query('per_page', $default);

        if ($perPage < 1) {
            return $default;
        }

        return min($perPage, $max);
    }

    /**
     * Validates query-string filters and returns the validated values.
     */
    protected function validateFilters(Request $request, array $rules): array
    {
        // Query-string booleans arrive as text. Accept "true"/"false" as aliases for "1"/"0"
        // so both common client conventions pass Laravel's strict boolean validation rule.
        foreach ($rules as $field => $fieldRules) {
            if (! in_array('boolean', $fieldRules, true)) {
                continue;
            }

            $value = $request->query($field);
            if ($value === 'true' || $value === 'false') {
                $request->merge([$field => $value === 'true' ? '1' : '0']);
            }
        }

        return $request->validate($rules);
    }
}
