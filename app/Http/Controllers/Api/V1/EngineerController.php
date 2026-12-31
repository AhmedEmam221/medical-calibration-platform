<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EngineerController extends ApiController
{
    /**
     * GET /engineers
     *
     * Directory of field engineers for assignment screens. Returns users whose role is
     * field_engineer (active and inactive unless filtered), ordered by name then id.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', User::class);

        $filters = $this->validateFilters($request, [
            'is_active' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $query = User::query()
            ->with(['organization', 'branch'])
            ->where('role', Roles::FIELD_ENGINEER);

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', (bool) $filters['is_active']);
        }

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $paginator = $query
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        return $this->respondPaginated($paginator, UserResource::class, 'Engineers retrieved.');
    }
}
