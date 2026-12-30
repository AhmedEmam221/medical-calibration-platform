<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Requests\StoreEquipmentDocumentRequest;
use App\Http\Requests\StoreEquipmentRequest;
use App\Http\Requests\UpdateEquipmentRequest;
use App\Http\Resources\CalibrationReportResource;
use App\Http\Resources\CalibrationRequestResource;
use App\Http\Resources\CertificateRecordResource;
use App\Http\Resources\EquipmentDocumentResource;
use App\Http\Resources\EquipmentResource;
use App\Models\CalibrationReport;
use App\Models\CalibrationRequest;
use App\Models\CalibrationRequestItem;
use App\Models\CertificateRecord;
use App\Models\Equipment;
use App\Models\EquipmentDocument;
use App\Models\User;
use App\Services\AuditService;
use App\Services\DashboardService;
use App\Support\EquipmentStatus;
use App\Support\ReportStatus;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EquipmentController extends ApiController
{
    public function __construct(private AuditService $audit)
    {
    }

    /** GET /equipment */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Equipment::class);

        $filters = $this->validateFilters($request, [
            'organization_id' => ['sometimes', 'integer'],
            'branch_id' => ['sometimes', 'integer'],
            'category_id' => ['sometimes', 'integer'],
            'equipment_operational_status' => ['sometimes', 'string', Rule::in(EquipmentStatus::ALL)],
            'overdue' => ['sometimes', 'boolean'],
            'due_before' => ['sometimes', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $query = Equipment::query()
            ->with(['organization', 'branch', 'category'])
            ->withCount('documents');

        $user = $request->user();

        if ($user->isCustomer()) {
            $query->whereIn('organization_id', $user->organizationIds());
        } elseif ($user->isEngineer()) {
            $equipmentIds = CalibrationRequestItem::query()
                ->whereHas('request.assignments', fn ($q) => $q->where('engineer_id', $user->id))
                ->select('equipment_id');
            $query->whereIn('id', $equipmentIds);
        }

        foreach (['organization_id', 'branch_id', 'category_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, (int) $filters[$field]);
            }
        }

        if (isset($filters['equipment_operational_status'])) {
            $query->where('equipment_operational_status', $filters['equipment_operational_status']);
        }

        $today = Carbon::today()->toDateString();

        if (array_key_exists('overdue', $filters)) {
            if ((bool) $filters['overdue']) {
                $query->whereNotNull('next_calibration_due_date')
                    ->whereDate('next_calibration_due_date', '<', $today)
                    ->where('equipment_operational_status', '!=', EquipmentStatus::RETIRED);
            } else {
                $query->where(function ($q) use ($today) {
                    $q->whereNull('next_calibration_due_date')
                        ->orWhereDate('next_calibration_due_date', '>=', $today)
                        ->orWhere('equipment_operational_status', EquipmentStatus::RETIRED);
                });
            }
        }

        if (isset($filters['due_before'])) {
            $query->whereNotNull('next_calibration_due_date')
                ->whereDate('next_calibration_due_date', '<=', Carbon::parse($filters['due_before'])->toDateString());
        }

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('manufacturer', 'like', "%{$search}%")
                    ->orWhere('model', 'like', "%{$search}%")
                    ->orWhere('serial_number', 'like', "%{$search}%")
                    ->orWhere('asset_tag', 'like', "%{$search}%");
            });
        }

        $paginator = $query->orderBy('name')->paginate($this->perPage($request))->withQueryString();

        return $this->respondPaginated($paginator, EquipmentResource::class, 'Equipment retrieved.');
    }

    /** POST /equipment */
    public function store(StoreEquipmentRequest $request): JsonResponse
    {
        $this->authorize('create', Equipment::class);

        $equipment = Equipment::create($request->validated());
        $equipment->load(['organization', 'branch', 'category'])->loadCount('documents');

        $this->audit->log('equipment.created', $equipment, [], [
            'organization_id' => $equipment->organization_id,
            'branch_id' => $equipment->branch_id,
            'category_id' => $equipment->category_id,
            'name' => $equipment->name,
            'serial_number' => $equipment->serial_number,
            'equipment_operational_status' => $equipment->equipment_operational_status,
        ], "Equipment {$equipment->name} created.");

        return $this->respondResource(new EquipmentResource($equipment), 'Equipment created.', 201);
    }

    /** GET /equipment/{equipment} */
    public function show(Equipment $equipment): JsonResponse
    {
        $this->authorize('view', $equipment);

        $equipment->load(['organization', 'branch', 'category', 'documents.uploadedBy'])->loadCount('documents');

        return $this->respondResource(new EquipmentResource($equipment), 'Equipment retrieved.');
    }

    /** PUT|PATCH /equipment/{equipment} */
    public function update(UpdateEquipmentRequest $request, Equipment $equipment): JsonResponse
    {
        $this->authorize('update', $equipment);

        $validated = $request->validated();
        $fields = array_keys($validated);
        $before = $equipment->only($fields);

        $equipment->fill($validated);

        if ($equipment->isDirty()) {
            $equipment->save();

            $after = $equipment->fresh()->only($fields);

            $this->audit->log('equipment.updated', $equipment, $this->serialiseDates($before), $this->serialiseDates($after), "Equipment {$equipment->name} updated.");
        }

        $equipment = $equipment->fresh()->load(['organization', 'branch', 'category'])->loadCount('documents');

        return $this->respondResource(new EquipmentResource($equipment), 'Equipment updated.');
    }

    /** GET /equipment/{equipment}/calibration-history */
    public function calibrationHistory(Request $request, Equipment $equipment): JsonResponse
    {
        $this->authorize('view', $equipment);

        /** @var User $user */
        $user = $request->user();

        $requestQuery = CalibrationRequest::query()
            ->whereHas('items', fn ($q) => $q->where('equipment_id', $equipment->id))
            ->with(DashboardService::REQUEST_RELATIONS)
            ->orderByDesc('id');

        $reportQuery = CalibrationReport::query()
            ->where('equipment_id', $equipment->id)
            ->with(DashboardService::REPORT_RELATIONS)
            ->orderByDesc('id');

        $certificateQuery = CertificateRecord::query()
            ->where('equipment_id', $equipment->id)
            ->with(DashboardService::CERTIFICATE_RELATIONS)
            ->orderByDesc('issued_at');

        if ($user->isEngineer()) {
            $assignedRequestIds = CalibrationRequest::query()
                ->whereHas('items', fn ($q) => $q->where('equipment_id', $equipment->id))
                ->whereHas('assignments', fn ($q) => $q->where('engineer_id', $user->id))
                ->pluck('id');

            $requestQuery->whereIn('id', $assignedRequestIds);
            $reportQuery->where('engineer_id', $user->id);
            $certificateQuery->whereIn('calibration_request_id', $assignedRequestIds);
        } elseif ($user->isCustomer()) {
            $reportQuery->whereIn('status', ReportStatus::CUSTOMER_VISIBLE);
        }

        $requests = $requestQuery->limit(100)->get();
        $reports = $reportQuery->limit(100)->get();
        $certificates = $certificateQuery->limit(100)->get();

        $equipment->load(['organization', 'branch', 'category'])->loadCount('documents');

        return $this->respond([
            'equipment' => (new EquipmentResource($equipment))->resolve($request),
            'requests' => CalibrationRequestResource::collection($requests)->resolve($request),
            'reports' => CalibrationReportResource::collection($reports)->resolve($request),
            'certificates' => CertificateRecordResource::collection($certificates)->resolve($request),
        ], 'Equipment calibration history retrieved.');
    }

    /** GET /equipment/{equipment}/documents */
    public function documents(Equipment $equipment): JsonResponse
    {
        $this->authorize('view', $equipment);

        $documents = $equipment->documents()->with('uploadedBy')->orderByDesc('id')->get();

        return $this->respond(
            EquipmentDocumentResource::collection($documents)->resolve(request()),
            'Equipment documents retrieved.'
        );
    }

    /** POST /equipment/{equipment}/documents (multipart/form-data) */
    public function storeDocument(StoreEquipmentDocumentRequest $request, Equipment $equipment): JsonResponse
    {
        $this->authorize('uploadDocument', $equipment);

        $validated = $request->validated();
        $file = $request->file('file');

        $path = $file->store('equipment-'.$equipment->id, 'equipment_documents');

        if ($path === false) {
            throw ApiException::unprocessable('FILE_UPLOAD_FAILED', 'The document could not be stored. Please try again.');
        }

        $document = $equipment->documents()->create([
            'uploaded_by_id' => $request->user()->id,
            'title' => $validated['title'],
            'document_type' => $validated['document_type'] ?? 'other',
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?: ($file->getClientMimeType() ?: 'application/octet-stream'),
            'file_size' => (int) $file->getSize(),
        ]);

        $this->audit->log('equipment_document.uploaded', $document, [], [
            'equipment_id' => $equipment->id,
            'title' => $document->title,
            'document_type' => $document->document_type,
            'original_name' => $document->original_name,
            'mime_type' => $document->mime_type,
            'file_size' => $document->file_size,
        ], "Document {$document->title} uploaded for equipment {$equipment->name}.");

        $document->load('uploadedBy');

        return $this->respondResource(new EquipmentDocumentResource($document), 'Document uploaded.', 201);
    }

    /**
     * Converts Carbon instances (date casts in getOriginal()) to strings for audit JSON.
     */
    private function serialiseDates(array $values): array
    {
        foreach ($values as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $values[$key] = $value->format('Y-m-d');
            }
        }

        return $values;
    }
}
