<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\StoreEquipmentCategoryRequest;
use App\Http\Resources\EquipmentCategoryResource;
use App\Models\EquipmentCategory;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EquipmentCategoryController extends ApiController
{
    public function __construct(private AuditService $audit)
    {
    }

    /** GET /equipment-categories */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', EquipmentCategory::class);

        $filters = $this->validateFilters($request, [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $query = EquipmentCategory::query()->withCount('equipment');

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $paginator = $query->orderBy('name')->paginate($this->perPage($request))->withQueryString();

        return $this->respondPaginated($paginator, EquipmentCategoryResource::class, 'Equipment categories retrieved.');
    }

    /** POST /equipment-categories */
    public function store(StoreEquipmentCategoryRequest $request): JsonResponse
    {
        $this->authorize('create', EquipmentCategory::class);

        $category = EquipmentCategory::create($request->validated());

        $this->audit->log('equipment_category.created', $category, [], $category->only(['name', 'description']), "Equipment category {$category->name} created.");

        return $this->respondResource(new EquipmentCategoryResource($category), 'Equipment category created.', 201);
    }

    /** PUT|PATCH /equipment-categories/{equipment_category} */
    public function update(Request $request, EquipmentCategory $equipmentCategory): JsonResponse
    {
        $this->authorize('update', $equipmentCategory);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('equipment_categories', 'name')->ignore($equipmentCategory->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $fields = array_keys($validated);
        $before = $equipmentCategory->only($fields);

        $equipmentCategory->fill($validated);

        if ($equipmentCategory->isDirty()) {
            $equipmentCategory->save();

            $this->audit->log('equipment_category.updated', $equipmentCategory, $before, $equipmentCategory->only($fields), "Equipment category {$equipmentCategory->name} updated.");
        }

        $equipmentCategory->loadCount('equipment');

        return $this->respondResource(new EquipmentCategoryResource($equipmentCategory->fresh()), 'Equipment category updated.');
    }
}
