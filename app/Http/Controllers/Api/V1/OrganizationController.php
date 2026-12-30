<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\StoreOrganizationRequest;
use App\Http\Requests\UpdateOrganizationRequest;
use App\Http\Resources\OrganizationResource;
use App\Models\Organization;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrganizationController extends ApiController
{
    public function __construct(private AuditService $audit)
    {
    }

    /** GET /organizations */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Organization::class);

        $filters = $this->validateFilters($request, [
            'type' => ['sometimes', 'string', Rule::in(Organization::TYPES)],
            'is_active' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $query = Organization::query()->withCount(['branches', 'equipment']);

        $user = $request->user();
        if ($user->isCustomer()) {
            $query->whereIn('id', $user->organizationIds());
        }

        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', (bool) $filters['is_active']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%");
            });
        }

        $paginator = $query->orderBy('name')->paginate($this->perPage($request))->withQueryString();

        return $this->respondPaginated($paginator, OrganizationResource::class, 'Organizations retrieved.');
    }

    /** POST /organizations */
    public function store(StoreOrganizationRequest $request): JsonResponse
    {
        $this->authorize('create', Organization::class);

        $organization = Organization::create($request->validated());

        $this->audit->log('organization.created', $organization, [], $organization->only([
            'name', 'type', 'code', 'email', 'phone', 'city', 'country', 'is_active',
        ]), "Organization {$organization->name} created.");

        $organization->loadCount(['branches', 'equipment']);

        return $this->respondResource(new OrganizationResource($organization), 'Organization created.', 201);
    }

    /** GET /organizations/{organization} */
    public function show(Organization $organization): JsonResponse
    {
        $this->authorize('view', $organization);

        $organization->load([
            'branches' => fn ($query) => $query->withCount('equipment')->orderBy('name'),
        ])->loadCount(['branches', 'equipment']);

        return $this->respondResource(new OrganizationResource($organization), 'Organization retrieved.');
    }

    /** PUT|PATCH /organizations/{organization} */
    public function update(UpdateOrganizationRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize('update', $organization);

        $validated = $request->validated();
        $fields = array_keys($validated);
        $before = $organization->only($fields);

        $organization->fill($validated);

        if ($organization->isDirty()) {
            $organization->save();

            $this->audit->log('organization.updated', $organization, $before, $organization->only($fields), "Organization {$organization->name} updated.");
        }

        $organization->loadCount(['branches', 'equipment']);

        return $this->respondResource(new OrganizationResource($organization->fresh()), 'Organization updated.');
    }
}
