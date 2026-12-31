<?php

use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\CalibrationReportController;
use App\Http\Controllers\Api\V1\CalibrationRequestController;
use App\Http\Controllers\Api\V1\CertificateController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\EngineerController;
use App\Http\Controllers\Api\V1\EngineerTaskController;
use App\Http\Controllers\Api\V1\EquipmentCategoryController;
use App\Http\Controllers\Api\V1\EquipmentController;
use App\Http\Controllers\Api\V1\EquipmentDocumentController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrganizationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes (v1)
|--------------------------------------------------------------------------
|
| Base URL: /api/v1
| Auth:     Authorization: Bearer <token>  (Laravel Sanctum personal access token)
|
| Authorization is enforced server-side with policies (and, for dashboards,
| the "role" middleware). Clients must never rely on role checks done in the UI.
|
*/

Route::prefix('v1')->group(function () {
    // ---------------------------------------------------------------- public
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

    // ----------------------------------------------------------- authenticated
    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/me', [AuthController::class, 'me']);

        // Dashboards (one dedicated endpoint per role)
        Route::get('dashboard/admin', [DashboardController::class, 'admin'])->middleware('role:admin');
        Route::get('dashboard/customer', [DashboardController::class, 'customer'])->middleware('role:customer');
        Route::get('dashboard/engineer', [DashboardController::class, 'engineer'])->middleware('role:field_engineer');

        // Organizations
        Route::get('organizations', [OrganizationController::class, 'index']);
        Route::post('organizations', [OrganizationController::class, 'store']);
        Route::get('organizations/{organization}', [OrganizationController::class, 'show']);
        Route::match(['put', 'patch'], 'organizations/{organization}', [OrganizationController::class, 'update']);

        // Branches
        Route::get('branches', [BranchController::class, 'index']);
        Route::post('branches', [BranchController::class, 'store']);
        Route::get('branches/{branch}', [BranchController::class, 'show']);
        Route::match(['put', 'patch'], 'branches/{branch}', [BranchController::class, 'update']);

        // Equipment categories
        Route::get('equipment-categories', [EquipmentCategoryController::class, 'index']);
        Route::post('equipment-categories', [EquipmentCategoryController::class, 'store']);
        Route::match(['put', 'patch'], 'equipment-categories/{equipment_category}', [EquipmentCategoryController::class, 'update']);

        // Equipment & documents
        Route::get('equipment', [EquipmentController::class, 'index']);
        Route::post('equipment', [EquipmentController::class, 'store']);
        Route::get('equipment/{equipment}', [EquipmentController::class, 'show']);
        Route::match(['put', 'patch'], 'equipment/{equipment}', [EquipmentController::class, 'update']);
        Route::get('equipment/{equipment}/calibration-history', [EquipmentController::class, 'calibrationHistory']);
        Route::get('equipment/{equipment}/documents', [EquipmentController::class, 'documents']);
        Route::post('equipment/{equipment}/documents', [EquipmentController::class, 'storeDocument']);
        Route::get('equipment-documents/{equipment_document}/download', [EquipmentDocumentController::class, 'download']);
        Route::delete('equipment-documents/{equipment_document}', [EquipmentDocumentController::class, 'destroy']);

        // Calibration requests
        Route::get('calibration-requests', [CalibrationRequestController::class, 'index']);
        Route::post('calibration-requests', [CalibrationRequestController::class, 'store']);
        Route::get('calibration-requests/{calibration_request}', [CalibrationRequestController::class, 'show']);
        Route::post('calibration-requests/{calibration_request}/acknowledge', [CalibrationRequestController::class, 'acknowledge']);
        Route::post('calibration-requests/{calibration_request}/schedule', [CalibrationRequestController::class, 'schedule']);
        Route::post('calibration-requests/{calibration_request}/assign-engineer', [CalibrationRequestController::class, 'assignEngineer']);
        Route::post('calibration-requests/{calibration_request}/cancel', [CalibrationRequestController::class, 'cancel']);
        Route::post('calibration-requests/{calibration_request}/reports', [CalibrationReportController::class, 'store']);

        // Engineer directory (admin + customer_service)
        Route::get('engineers', [EngineerController::class, 'index']);

        // Engineer tasks (field_engineer + admin)
        Route::get('engineer/tasks', [EngineerTaskController::class, 'index']);
        Route::get('engineer/tasks/{calibration_request}', [EngineerTaskController::class, 'show']);
        Route::post('engineer/tasks/{calibration_request}/start', [EngineerTaskController::class, 'start']);

        // Calibration reports & review workflow
        Route::get('reports', [CalibrationReportController::class, 'index']);
        Route::get('reports/pending-review', [CalibrationReportController::class, 'pendingReview']);
        Route::get('reports/{report}', [CalibrationReportController::class, 'show']);
        Route::match(['put', 'patch'], 'reports/{report}/draft', [CalibrationReportController::class, 'updateDraft']);
        Route::post('reports/{report}/submit', [CalibrationReportController::class, 'submit']);
        Route::post('reports/{report}/start-review', [CalibrationReportController::class, 'startReview']);
        Route::post('reports/{report}/review', [CalibrationReportController::class, 'review']);
        Route::post('reports/{report}/final-approval', [CalibrationReportController::class, 'finalApproval']);

        // Certificates
        Route::get('certificates', [CertificateController::class, 'index']);
        Route::get('certificates/{certificate}', [CertificateController::class, 'show']);
        Route::get('certificates/{certificate}/download', [CertificateController::class, 'download']);

        // Notifications (always scoped to the authenticated user)
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead']);

        // Audit logs (admin only)
        Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('role:admin');
    });
});
