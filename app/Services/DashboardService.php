<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\CalibrationReport;
use App\Models\CalibrationRequest;
use App\Models\CertificateRecord;
use App\Models\Equipment;
use App\Models\User;
use App\Support\CalibrationStatus;
use App\Support\EquipmentStatus;
use App\Support\ReportStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    /**
     * Relations required by CalibrationRequestResource.
     */
    public const REQUEST_RELATIONS = [
        'organization',
        'branch',
        'requestedBy',
        'acknowledgedBy',
        'cancelledBy',
        'items.equipment',
        'appointment',
        'activeAssignment.engineer',
        'reports.currentVersion',
        'reports.certificate',
        'certificates',
    ];

    /**
     * Relations required by CalibrationReportResource.
     */
    public const REPORT_RELATIONS = [
        'request.organization',
        'request.branch',
        'equipment',
        'engineer',
        'currentVersion.measurements',
        'versions.measurements',
        'versions.createdBy',
        'reviews.reviewer',
        'certificate.organization',
        'certificate.equipment',
        'certificate.request',
        'certificate.issuedBy',
        'technicallyApprovedBy',
        'finalApprovedBy',
    ];

    /**
     * Relations required by CertificateRecordResource.
     */
    public const CERTIFICATE_RELATIONS = [
        'organization',
        'equipment',
        'request',
        'issuedBy',
    ];

    /**
     * Relations required by EquipmentResource.
     */
    public const EQUIPMENT_RELATIONS = [
        'organization',
        'branch',
        'category',
    ];

    public function admin(): array
    {
        $today = Carbon::today();
        $in30Days = $today->copy()->addDays(30);

        $requestsByStatus = $this->countsByStatus(CalibrationRequest::query(), CalibrationStatus::ALL);
        $equipmentByStatus = $this->countsByStatus(Equipment::query(), EquipmentStatus::ALL, 'equipment_operational_status');

        $overdueEquipment = Equipment::query()
            ->whereNotNull('next_calibration_due_date')
            ->whereDate('next_calibration_due_date', '<', $today->toDateString())
            ->where('equipment_operational_status', '!=', EquipmentStatus::RETIRED)
            ->count();

        $dueSoonEquipment = Equipment::query()
            ->whereNotNull('next_calibration_due_date')
            ->whereBetween('next_calibration_due_date', [$today->toDateString(), $in30Days->toDateString()])
            ->where('equipment_operational_status', '!=', EquipmentStatus::RETIRED)
            ->count();

        $recentRequests = CalibrationRequest::with(self::REQUEST_RELATIONS)
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        $upcomingCalibrations = Equipment::with(self::EQUIPMENT_RELATIONS)
            ->whereNotNull('next_calibration_due_date')
            ->whereBetween('next_calibration_due_date', [$today->toDateString(), $in30Days->toDateString()])
            ->where('equipment_operational_status', '!=', EquipmentStatus::RETIRED)
            ->orderBy('next_calibration_due_date')
            ->limit(10)
            ->get();

        return [
            'requests' => [
                'total' => array_sum($requestsByStatus),
                'open' => $this->sumStatuses($requestsByStatus, CalibrationStatus::ACTIVE),
                'by_status' => $requestsByStatus,
                'unassigned_scheduled' => CalibrationRequest::where('status', CalibrationStatus::SCHEDULED)
                    ->whereDoesntHave('assignments', fn (Builder $query) => $query->where('is_active', true))
                    ->count(),
            ],
            'reports' => [
                'awaiting_technical_review' => CalibrationReport::where('status', ReportStatus::SUBMITTED)->count(),
                'under_technical_review' => CalibrationReport::where('status', ReportStatus::UNDER_TECHNICAL_REVIEW)->count(),
                'awaiting_final_approval' => CalibrationReport::where('status', ReportStatus::TECHNICALLY_APPROVED)->count(),
                'returned_for_correction' => CalibrationReport::where('status', ReportStatus::RETURNED_FOR_CORRECTION)->count(),
            ],
            'equipment' => [
                'total' => array_sum($equipmentByStatus),
                'by_status' => $equipmentByStatus,
                'overdue_calibration' => $overdueEquipment,
                'due_within_30_days' => $dueSoonEquipment,
            ],
            'certificates' => [
                'total' => CertificateRecord::count(),
                'issued' => CertificateRecord::where('status', CertificateRecord::STATUS_ISSUED)->count(),
            ],
            'organizations' => [
                'total' => DB::table('organizations')->count(),
                'customers' => DB::table('organizations')->where('type', 'customer')->count(),
            ],
            'engineers' => [
                'active' => User::where('role', 'field_engineer')->where('is_active', true)->count(),
            ],
            'recent_requests' => $recentRequests,
            'upcoming_calibrations' => $upcomingCalibrations,
        ];
    }

    public function customer(User $user): array
    {
        $organizationIds = $user->organizationIds();
        $today = Carbon::today();
        $in30Days = $today->copy()->addDays(30);

        $requestScope = fn () => CalibrationRequest::query()->whereIn('organization_id', $organizationIds);
        $equipmentScope = fn () => Equipment::query()->whereIn('organization_id', $organizationIds);

        $requestsByStatus = $this->countsByStatus($requestScope(), CalibrationStatus::ALL);
        $equipmentByStatus = $this->countsByStatus($equipmentScope(), EquipmentStatus::ALL, 'equipment_operational_status');

        $overdueEquipment = $equipmentScope()
            ->whereNotNull('next_calibration_due_date')
            ->whereDate('next_calibration_due_date', '<', $today->toDateString())
            ->where('equipment_operational_status', '!=', EquipmentStatus::RETIRED)
            ->count();

        $dueSoonEquipment = $equipmentScope()
            ->whereNotNull('next_calibration_due_date')
            ->whereBetween('next_calibration_due_date', [$today->toDateString(), $in30Days->toDateString()])
            ->where('equipment_operational_status', '!=', EquipmentStatus::RETIRED)
            ->count();

        $recentRequests = CalibrationRequest::with(self::REQUEST_RELATIONS)
            ->whereIn('organization_id', $organizationIds)
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        $recentCertificates = CertificateRecord::with(self::CERTIFICATE_RELATIONS)
            ->whereIn('organization_id', $organizationIds)
            ->orderByDesc('issued_at')
            ->limit(5)
            ->get();

        $upcomingAppointments = Appointment::with(['request.organization', 'request.branch'])
            ->where('status', Appointment::STATUS_SCHEDULED)
            ->whereDate('scheduled_date', '>=', $today->toDateString())
            ->whereHas('request', fn (Builder $query) => $query->whereIn('organization_id', $organizationIds))
            ->orderBy('scheduled_date')
            ->orderBy('start_time')
            ->limit(5)
            ->get()
            ->map(fn (Appointment $appointment) => [
                'id' => $appointment->id,
                'calibration_request_id' => $appointment->calibration_request_id,
                'request_number' => $appointment->request ? $appointment->request->request_number : null,
                'scheduled_date' => $appointment->scheduled_date ? $appointment->scheduled_date->format('Y-m-d') : null,
                'start_time' => $appointment->start_time ? substr((string) $appointment->start_time, 0, 5) : null,
                'end_time' => $appointment->end_time ? substr((string) $appointment->end_time, 0, 5) : null,
                'location' => $appointment->location,
                'branch' => $appointment->request && $appointment->request->branch ? [
                    'id' => $appointment->request->branch->id,
                    'name' => $appointment->request->branch->name,
                ] : null,
            ])
            ->values()
            ->all();

        $upcomingCalibrations = Equipment::with(self::EQUIPMENT_RELATIONS)
            ->whereIn('organization_id', $organizationIds)
            ->whereNotNull('next_calibration_due_date')
            ->whereBetween('next_calibration_due_date', [$today->toDateString(), $in30Days->toDateString()])
            ->where('equipment_operational_status', '!=', EquipmentStatus::RETIRED)
            ->orderBy('next_calibration_due_date')
            ->limit(10)
            ->get();

        return [
            'requests' => [
                'total' => array_sum($requestsByStatus),
                'open' => $this->sumStatuses($requestsByStatus, CalibrationStatus::ACTIVE),
                'by_status' => $requestsByStatus,
            ],
            'equipment' => [
                'total' => array_sum($equipmentByStatus),
                'by_status' => $equipmentByStatus,
                'overdue_calibration' => $overdueEquipment,
                'due_within_30_days' => $dueSoonEquipment,
            ],
            'certificates' => [
                'total' => CertificateRecord::whereIn('organization_id', $organizationIds)->count(),
                'issued' => CertificateRecord::whereIn('organization_id', $organizationIds)
                    ->where('status', CertificateRecord::STATUS_ISSUED)
                    ->count(),
            ],
            'recent_requests' => $recentRequests,
            'recent_certificates' => $recentCertificates,
            'upcoming_appointments' => $upcomingAppointments,
            'upcoming_calibrations' => $upcomingCalibrations,
        ];
    }

    public function engineer(User $user): array
    {
        $assignedRequests = fn () => CalibrationRequest::query()
            ->whereHas('assignments', fn (Builder $query) => $query->where('engineer_id', $user->id));

        $tasksByStatus = $this->countsByStatus($assignedRequests(), CalibrationStatus::ALL);

        $activeTaskStatuses = [
            CalibrationStatus::SCHEDULED,
            CalibrationStatus::IN_PROGRESS,
            CalibrationStatus::REPORT_SUBMITTED,
            CalibrationStatus::TECHNICAL_REVIEW,
            CalibrationStatus::TECHNICALLY_APPROVED,
            CalibrationStatus::RETURNED_FOR_CORRECTION,
        ];

        $activeTasks = CalibrationRequest::with(self::REQUEST_RELATIONS)
            ->whereHas('assignments', fn (Builder $query) => $query->where('engineer_id', $user->id)->where('is_active', true))
            ->whereIn('status', $activeTaskStatuses)
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $reportsByStatus = $this->countsByStatus(
            CalibrationReport::query()->where('engineer_id', $user->id),
            ReportStatus::ALL
        );

        $editableReports = CalibrationReport::with(self::REPORT_RELATIONS)
            ->where('engineer_id', $user->id)
            ->whereIn('status', ReportStatus::EDITABLE)
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get();

        return [
            'tasks' => [
                'total' => array_sum($tasksByStatus),
                'active' => $this->sumStatuses($tasksByStatus, $activeTaskStatuses),
                'completed' => $tasksByStatus[CalibrationStatus::CERTIFICATE_ISSUED] ?? 0,
                'by_status' => $tasksByStatus,
            ],
            'reports' => [
                'total' => array_sum($reportsByStatus),
                'drafts' => ($reportsByStatus[ReportStatus::DRAFT] ?? 0) + ($reportsByStatus[ReportStatus::RETURNED_FOR_CORRECTION] ?? 0),
                'by_status' => $reportsByStatus,
            ],
            'scheduled_visits' => CalibrationRequest::with(self::REQUEST_RELATIONS)
                ->whereHas('assignments', fn (Builder $query) => $query->where('engineer_id', $user->id)->where('is_active', true))
                ->where('status', CalibrationStatus::SCHEDULED)
                ->orderBy('scheduled_date')
                ->limit(5)
                ->get(),
            'active_tasks' => $activeTasks,
            'editable_reports' => $editableReports,
        ];
    }

    /**
     * @param  array<int, string>  $statuses
     * @return array<string, int>
     */
    private function countsByStatus(Builder $query, array $statuses, string $column = 'status'): array
    {
        $counts = array_fill_keys($statuses, 0);

        $rows = $query
            ->select($column, DB::raw('COUNT(*) as aggregate'))
            ->groupBy($column)
            ->pluck('aggregate', $column);

        foreach ($rows as $status => $aggregate) {
            if (array_key_exists($status, $counts)) {
                $counts[$status] = (int) $aggregate;
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<int, string>  $statuses
     */
    private function sumStatuses(array $counts, array $statuses): int
    {
        $sum = 0;

        foreach ($statuses as $status) {
            $sum += $counts[$status] ?? 0;
        }

        return $sum;
    }
}
