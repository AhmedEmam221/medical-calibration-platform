<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\StoreBranchRequest;
use App\Http\Requests\UpdateBranchRequest;
use App\Http\Resources\BranchResource;
use App\Models\Branch;
use App\Models\CalibrationRequest;
use App\Models\Equipment;
use App\Services\AuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BranchController extends ApiController
{
    public function __construct(private AuditService $audit)
    {
    }

    /** GET /branches */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Branch::class);

        $filters = $this->validateFilters($request, [
            'organization_id' => ['sometimes', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $query = Branch::query()->with('organization')->withCount('equipment');
        $user = $request->user();

        if ($user->isCustomer()) {
            $query->whereIn('organization_id', $user->organizationIds());
        } elseif ($user->isEngineer()) {
            $this->scopeToEngineer($query, (int) $user->id);
        }

        if (isset($filters['organization_id'])) {
            $query->where('organization_id', (int) $filters['organization_id']);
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

        return $this->respondPaginated($paginator, BranchResource::class, 'Branches retrieved.');
    }

    /** POST /branches */
    public function store(StoreBranchRequest $request): JsonResponse
    {
        $this->authorize('create', Branch::class);

        $branch = Branch::create($request->validated());
        $branch->load('organization');

        $this->audit->log('branch.created', $branch, [], $branch->only([
            'organization_id', 'name', 'code', 'city', 'phone', 'is_active',
        ]), "Branch {$branch->name} created.");

        return $this->respondResource(new BranchResource($branch), 'Branch created.', 201);
    }

    /** GET /branches/{branch} */
    public function show(Branch $branch): JsonResponse
    {
        $this->authorize('view', $branch);

        $branch->load('organization')->loadCount('equipment');

        return $this->respondResource(new BranchResource($branch), 'Branch retrieved.');
    }

    /** PUT|PATCH /branches/{branch} */
    public function update(UpdateBranchRequest $request, Branch $branch): JsonResponse
    {
        $this->authorize('update', $branch);

        $validated = $request->validated();
        $fields = array_keys($validated);
        $before = $branch->only($fields);

        $branch->fill($validated);

        if ($branch->isDirty()) {
            $branch->save();

            $this->audit->log('branch.updated', $branch, $before, $branch->only($fields), "Branch {$branch->name} updated.");
        }

        $branch->load('organization')->loadCount('equipment');

        return $this->respondResource(new BranchResource($branch->fresh()), 'Branch updated.');
    }

    /**
     * Engineers only see branches they have been assigned work in.
     */
    private function scopeToEngineer(Builder $query, int $engineerId): void
    {
        $requestBranchIds = CalibrationRequest::whereHas('assignments', function ($q) use ($engineerId) {
            $q->where('engineer_id', $engineerId);
        })->pluck('branch_id');

        $equipmentBranchIds = Equipment::whereHas('requestItems.request.assignments', function ($q) use ($engineerId) {
            $q->where('engineer_id', $engineerId);
        })->pluck('branch_id');

        $branchIds = $requestBranchIds->merge($equipmentBranchIds)->unique()->values()->all();

        $query->whereIn('id', $branchIds);
    }
}
