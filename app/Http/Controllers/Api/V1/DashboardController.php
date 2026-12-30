<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\CalibrationReportResource;
use App\Http\Resources\CalibrationRequestResource;
use App\Http\Resources\CertificateRecordResource;
use App\Http\Resources\EquipmentResource;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends ApiController
{
    public function __construct(private DashboardService $dashboard)
    {
    }

    /** GET /dashboard/admin — role: admin */
    public function admin(Request $request): JsonResponse
    {
        $data = $this->dashboard->admin();

        return $this->respond([
            'requests' => $data['requests'],
            'reports' => $data['reports'],
            'equipment' => $data['equipment'],
            'certificates' => $data['certificates'],
            'organizations' => $data['organizations'],
            'engineers' => $data['engineers'],
            'recent_requests' => CalibrationRequestResource::collection($data['recent_requests'])->resolve($request),
            'upcoming_calibrations' => EquipmentResource::collection($data['upcoming_calibrations'])->resolve($request),
        ], 'Admin dashboard retrieved.');
    }

    /** GET /dashboard/customer — role: customer */
    public function customer(Request $request): JsonResponse
    {
        $data = $this->dashboard->customer($request->user());

        return $this->respond([
            'requests' => $data['requests'],
            'equipment' => $data['equipment'],
            'certificates' => $data['certificates'],
            'recent_requests' => CalibrationRequestResource::collection($data['recent_requests'])->resolve($request),
            'recent_certificates' => CertificateRecordResource::collection($data['recent_certificates'])->resolve($request),
            'upcoming_appointments' => $data['upcoming_appointments'],
            'upcoming_calibrations' => EquipmentResource::collection($data['upcoming_calibrations'])->resolve($request),
        ], 'Customer dashboard retrieved.');
    }

    /** GET /dashboard/engineer — role: field_engineer */
    public function engineer(Request $request): JsonResponse
    {
        $data = $this->dashboard->engineer($request->user());

        return $this->respond([
            'tasks' => $data['tasks'],
            'reports' => $data['reports'],
            'scheduled_visits' => CalibrationRequestResource::collection($data['scheduled_visits'])->resolve($request),
            'active_tasks' => CalibrationRequestResource::collection($data['active_tasks'])->resolve($request),
            'editable_reports' => CalibrationReportResource::collection($data['editable_reports'])->resolve($request),
        ], 'Engineer dashboard retrieved.');
    }
}
