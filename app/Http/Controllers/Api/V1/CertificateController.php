<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\CertificateRecordResource;
use App\Models\CalibrationRequest;
use App\Models\CertificateRecord;
use App\Services\CertificateService;
use App\Services\DashboardService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CertificateController extends ApiController
{
    public function __construct(private CertificateService $certificates)
    {
    }

    /** GET /certificates */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', CertificateRecord::class);

        $filters = $this->validateFilters($request, [
            'status' => ['sometimes', 'string', Rule::in(CertificateRecord::STATUSES)],
            'organization_id' => ['sometimes', 'integer'],
            'equipment_id' => ['sometimes', 'integer'],
            'calibration_request_id' => ['sometimes', 'integer'],
            'issued_from' => ['sometimes', 'date'],
            'issued_to' => ['sometimes', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $query = CertificateRecord::query()->with(DashboardService::CERTIFICATE_RELATIONS);
        $user = $request->user();

        if ($user->isCustomer()) {
            $query->whereIn('organization_id', $user->organizationIds());
        } elseif ($user->isEngineer()) {
            $assignedRequestIds = CalibrationRequest::query()
                ->whereHas('assignments', fn ($q) => $q->where('engineer_id', $user->id))
                ->select('id');
            $query->whereIn('calibration_request_id', $assignedRequestIds);
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['organization_id'])) {
            $query->where('organization_id', (int) $filters['organization_id']);
        }
        if (isset($filters['equipment_id'])) {
            $query->where('equipment_id', (int) $filters['equipment_id']);
        }
        if (isset($filters['calibration_request_id'])) {
            $query->where('calibration_request_id', (int) $filters['calibration_request_id']);
        }
        if (isset($filters['issued_from'])) {
            $query->whereDate('issued_at', '>=', Carbon::parse($filters['issued_from'])->toDateString());
        }
        if (isset($filters['issued_to'])) {
            $query->whereDate('issued_at', '<=', Carbon::parse($filters['issued_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('certificate_number', 'like', "%{$search}%")
                    ->orWhere('verification_code', 'like', "%{$search}%");
            });
        }

        $paginator = $query->orderByDesc('id')->paginate($this->perPage($request))->withQueryString();

        return $this->respondPaginated($paginator, CertificateRecordResource::class, 'Certificates retrieved.');
    }

    /** GET /certificates/{certificate} */
    public function show(CertificateRecord $certificate): JsonResponse
    {
        $this->authorize('view', $certificate);

        $certificate->load(DashboardService::CERTIFICATE_RELATIONS);

        return $this->respondResource(new CertificateRecordResource($certificate), 'Certificate retrieved.');
    }

    /** GET /certificates/{certificate}/download */
    public function download(CertificateRecord $certificate): BinaryFileResponse
    {
        $this->authorize('download', $certificate);

        $disk = Storage::disk('certificates');

        if (! $certificate->file_path || ! $disk->exists($certificate->file_path)) {
            // Regenerate the document on demand if the stored copy is missing.
            $path = $this->certificates->generatePdf($certificate);
            $certificate->file_path = $path;
            $certificate->save();
        }

        return response()->download(
            $disk->path($certificate->file_path),
            $certificate->certificate_number.'.pdf',
            ['Content-Type' => 'application/pdf']
        );
    }
}
