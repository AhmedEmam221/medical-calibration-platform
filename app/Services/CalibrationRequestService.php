<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\CalibrationRequest;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\User;
use App\Support\CalibrationStatus;
use App\Support\RequestPriority;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CalibrationRequestService
{
    public function __construct(
        private WorkflowService $workflow,
        private AuditService $audit,
        private NotificationService $notifications
    ) {
    }

    public function create(User $actor, array $data): CalibrationRequest
    {
        return DB::transaction(function () use ($actor, $data) {
            $organizationId = $this->resolveOrganizationId($actor, $data);

            $branch = Branch::find($data['branch_id'] ?? 0);
            if (! $branch) {
                throw ValidationException::withMessages(['branch_id' => ['The selected branch does not exist.']]);
            }
            if ((int) $branch->organization_id !== $organizationId) {
                throw ValidationException::withMessages(['branch_id' => ['The selected branch does not belong to the selected organization.']]);
            }

            $equipmentIds = array_values(array_unique(array_map('intval', $data['equipment_ids'] ?? [])));
            if (empty($equipmentIds)) {
                throw ValidationException::withMessages(['equipment_ids' => ['At least one equipment item is required.']]);
            }

            $equipment = Equipment::whereIn('id', $equipmentIds)->get()->keyBy('id');

            foreach ($equipmentIds as $equipmentId) {
                $item = $equipment->get($equipmentId);
                if (! $item || (int) $item->organization_id !== $organizationId) {
                    throw ValidationException::withMessages(['equipment_ids' => ['All selected equipment must belong to the request organization.']]);
                }
                if ($item->isRetired()) {
                    throw ValidationException::withMessages(['equipment_ids' => ["Equipment #{$item->id} ({$item->name}) is retired and cannot be calibrated."]]);
                }
            }

            $request = CalibrationRequest::create([
                'request_number' => $this->nextRequestNumber(),
                'organization_id' => $organizationId,
                'branch_id' => $branch->id,
                'requested_by_id' => $actor->id,
                'description' => $data['description'] ?? null,
                'priority' => $data['priority'] ?? RequestPriority::NORMAL,
                'status' => CalibrationStatus::NEW,
            ]);

            foreach ($equipmentIds as $equipmentId) {
                $request->items()->create(['equipment_id' => $equipmentId]);
            }

            $this->audit->log('calibration_request.created', $request, [], [
                'request_number' => $request->request_number,
                'organization_id' => $organizationId,
                'branch_id' => $branch->id,
                'equipment_ids' => $equipmentIds,
                'priority' => $request->priority,
                'status' => $request->status,
            ], "Calibration request {$request->request_number} created.", $actor);

            $this->notifications->notifyRoles(
                [Roles::ADMIN, Roles::CUSTOMER_SERVICE],
                'request.created',
                'New calibration request',
                "Request {$request->request_number} was submitted and is waiting for review.",
                ['request_id' => $request->id, 'request_number' => $request->request_number],
                $actor->id
            );

            return $request;
        });
    }

    /**
     * NEW -> UNDER_REVIEW
     */
    public function acknowledge(CalibrationRequest $request, User $actor): CalibrationRequest
    {
        return DB::transaction(function () use ($request, $actor) {
            $request = $this->lockRequest($request->id);

            if ($request->status !== CalibrationStatus::NEW) {
                throw ApiException::conflict(
                    'INVALID_STATE_TRANSITION',
                    "Only requests in NEW status can be acknowledged (current status: {$request->status}).",
                    $this->transitionDetails('calibration_request', $request->status, CalibrationStatus::UNDER_REVIEW)
                );
            }

            $from = $request->status;
            $this->workflow->transitionRequest($request, CalibrationStatus::UNDER_REVIEW);

            $request->acknowledged_at = now();
            $request->acknowledged_by_id = $actor->id;
            $request->save();

            $this->audit->log('calibration_request.acknowledged', $request, ['status' => $from], [
                'status' => $request->status,
                'acknowledged_by_id' => $actor->id,
            ], "Calibration request {$request->request_number} acknowledged.", $actor);

            $this->notifyRequestCustomers(
                $request,
                $actor,
                'request.under_review',
                'Calibration request under review',
                "Your calibration request {$request->request_number} is now under review."
            );

            return $request;
        });
    }

    /**
     * UNDER_REVIEW -> SCHEDULED, or reschedule while SCHEDULED.
     */
    public function schedule(CalibrationRequest $request, User $actor, array $data): CalibrationRequest
    {
        return DB::transaction(function () use ($request, $actor, $data) {
            $request = $this->lockRequest($request->id);

            if (! in_array($request->status, [CalibrationStatus::UNDER_REVIEW, CalibrationStatus::SCHEDULED], true)) {
                throw ApiException::conflict(
                    'INVALID_STATE_TRANSITION',
                    "Requests can only be scheduled from UNDER_REVIEW or SCHEDULED status (current status: {$request->status}).",
                    $this->transitionDetails('calibration_request', $request->status, CalibrationStatus::SCHEDULED)
                );
            }

            $fromStatus = $request->status;
            $oldScheduledDate = $request->scheduled_date ? $request->scheduled_date->format('Y-m-d') : null;

            // Any previously scheduled appointment is superseded by the new one.
            $request->appointments()
                ->where('status', Appointment::STATUS_SCHEDULED)
                ->update(['status' => Appointment::STATUS_CANCELLED]);

            $appointment = $request->appointments()->create([
                'branch_id' => $request->branch_id,
                'scheduled_date' => $data['scheduled_date'],
                'start_time' => $data['start_time'] ?? null,
                'end_time' => $data['end_time'] ?? null,
                'location' => $data['location'] ?? null,
                'status' => Appointment::STATUS_SCHEDULED,
                'notes' => $data['notes'] ?? null,
                'created_by_id' => $actor->id,
            ]);

            $this->workflow->transitionRequest($request, CalibrationStatus::SCHEDULED);
            $request->scheduled_date = $data['scheduled_date'];
            $request->save();

            $this->audit->log('calibration_request.scheduled', $request, [
                'status' => $fromStatus,
                'scheduled_date' => $oldScheduledDate,
            ], [
                'status' => $request->status,
                'appointment_id' => $appointment->id,
                'scheduled_date' => $appointment->scheduled_date->format('Y-m-d'),
                'start_time' => $appointment->start_time,
                'end_time' => $appointment->end_time,
                'location' => $appointment->location,
            ], "Calibration request {$request->request_number} scheduled for {$appointment->scheduled_date->format('Y-m-d')}.", $actor);

            $this->notifyRequestCustomers(
                $request,
                $actor,
                'request.scheduled',
                'Calibration visit scheduled',
                "Calibration request {$request->request_number} is scheduled for {$appointment->scheduled_date->format('Y-m-d')}.",
                ['appointment_id' => $appointment->id, 'scheduled_date' => $appointment->scheduled_date->format('Y-m-d')]
            );

            return $request;
        });
    }

    /**
     * Assign (or replace) the field engineer of a SCHEDULED request.
     */
    public function assignEngineer(CalibrationRequest $request, User $actor, int $engineerId, ?string $notes = null): CalibrationRequest
    {
        $engineer = User::find($engineerId);
        if (! $engineer || $engineer->role !== Roles::FIELD_ENGINEER || ! $engineer->is_active) {
            throw ValidationException::withMessages(['engineer_id' => ['The selected user is not an active field engineer.']]);
        }

        return DB::transaction(function () use ($request, $actor, $engineer, $notes) {
            $request = $this->lockRequest($request->id);

            if ($request->status !== CalibrationStatus::SCHEDULED) {
                throw ApiException::conflict(
                    'INVALID_STATE_TRANSITION',
                    "Engineers can only be assigned while the request is SCHEDULED (current status: {$request->status}).",
                    [
                        'entity' => 'calibration_request',
                        'current_status' => $request->status,
                        'allowed_current_statuses' => [CalibrationStatus::SCHEDULED],
                    ]
                );
            }

            $active = $request->assignments()->where('is_active', true)->lockForUpdate()->first();

            if ($active && (int) $active->engineer_id === (int) $engineer->id) {
                throw ApiException::conflict(
                    'ENGINEER_ALREADY_ASSIGNED',
                    'This engineer is already actively assigned to the request.',
                    ['assignment_id' => $active->id, 'engineer_id' => $engineer->id]
                );
            }

            $oldValues = [];
            if ($active) {
                $active->is_active = false;
                $active->unassigned_at = now();
                $active->save();
                $oldValues = ['assignment_id' => $active->id, 'engineer_id' => $active->engineer_id];

                $previousEngineer = User::find($active->engineer_id);
                if ($previousEngineer) {
                    $this->notifications->notify(
                        $previousEngineer,
                        'task.unassigned',
                        'Task reassigned',
                        "Calibration request {$request->request_number} has been reassigned to another engineer.",
                        ['request_id' => $request->id, 'request_number' => $request->request_number]
                    );
                }
            }

            $assignment = $request->assignments()->create([
                'engineer_id' => $engineer->id,
                'assigned_by_id' => $actor->id,
                'assigned_at' => now(),
                'is_active' => true,
                'notes' => $notes,
            ]);

            $this->audit->log('calibration_request.engineer_assigned', $request, $oldValues, [
                'assignment_id' => $assignment->id,
                'engineer_id' => $engineer->id,
                'replaced_assignment_id' => $active ? $active->id : null,
                'notes' => $notes,
            ], "Engineer {$engineer->name} assigned to {$request->request_number}.", $actor);

            $this->notifications->notify(
                $engineer,
                'task.assigned',
                'New calibration task assigned',
                "You have been assigned to calibration request {$request->request_number}.",
                ['request_id' => $request->id, 'request_number' => $request->request_number]
            );

            return $request;
        });
    }

    /**
     * Cancel a request (status rules differ for customers and operations).
     */
    public function cancel(CalibrationRequest $request, User $actor, string $reason): CalibrationRequest
    {
        return DB::transaction(function () use ($request, $actor, $reason) {
            $request = $this->lockRequest($request->id);

            $allowed = $actor->isCustomer()
                ? CalibrationStatus::CANCELLABLE_BY_CUSTOMER
                : CalibrationStatus::CANCELLABLE_BY_OPERATIONS;

            if (! in_array($request->status, $allowed, true)) {
                throw ApiException::conflict(
                    'INVALID_STATE_TRANSITION',
                    "Calibration requests in {$request->status} status cannot be cancelled.",
                    [
                        'entity' => 'calibration_request',
                        'current_status' => $request->status,
                        'target_status' => CalibrationStatus::CANCELLED,
                        'allowed_transitions' => $allowed,
                    ]
                );
            }

            $from = $request->status;
            $this->workflow->transitionRequest($request, CalibrationStatus::CANCELLED);

            $request->cancellation_reason = $reason;
            $request->cancelled_at = now();
            $request->cancelled_by_id = $actor->id;
            $request->save();

            $request->appointments()
                ->where('status', Appointment::STATUS_SCHEDULED)
                ->update(['status' => Appointment::STATUS_CANCELLED]);

            $activeAssignments = $request->assignments()->where('is_active', true)->get();
            foreach ($activeAssignments as $assignment) {
                $assignment->is_active = false;
                $assignment->unassigned_at = now();
                $assignment->save();

                $engineer = User::find($assignment->engineer_id);
                if ($engineer) {
                    $this->notifications->notify(
                        $engineer,
                        'task.cancelled',
                        'Task cancelled',
                        "Calibration request {$request->request_number} has been cancelled: {$reason}",
                        ['request_id' => $request->id, 'request_number' => $request->request_number]
                    );
                }
            }

            $this->audit->log('calibration_request.cancelled', $request, ['status' => $from], [
                'status' => $request->status,
                'reason' => $reason,
                'cancelled_by_id' => $actor->id,
            ], "Calibration request {$request->request_number} cancelled.", $actor);

            $this->notifyRequestCustomers(
                $request,
                $actor,
                'request.cancelled',
                'Calibration request cancelled',
                "Calibration request {$request->request_number} has been cancelled. Reason: {$reason}",
                ['reason' => $reason]
            );

            return $request;
        });
    }

    /**
     * SCHEDULED -> IN_PROGRESS (performed by the assigned engineer).
     */
    public function startWork(CalibrationRequest $request, User $actor): CalibrationRequest
    {
        return DB::transaction(function () use ($request, $actor) {
            $request = $this->lockRequest($request->id);

            if (! $actor->isAdmin() && ! $actor->isActiveAssignee($request->id)) {
                throw ApiException::forbidden('Only the assigned engineer can start this task.', 'FORBIDDEN');
            }

            if ($request->status !== CalibrationStatus::SCHEDULED) {
                throw ApiException::conflict(
                    'INVALID_STATE_TRANSITION',
                    "Tasks can only be started from SCHEDULED status (current status: {$request->status}).",
                    $this->transitionDetails('calibration_request', $request->status, CalibrationStatus::IN_PROGRESS)
                );
            }

            $from = $request->status;
            $this->workflow->transitionRequest($request, CalibrationStatus::IN_PROGRESS);

            $request->work_started_at = now();
            $request->save();

            $this->audit->log('calibration_request.work_started', $request, ['status' => $from], [
                'status' => $request->status,
                'work_started_at' => $request->work_started_at->toJSON(),
            ], "Work started on {$request->request_number}.", $actor);

            $this->notifications->notifyRoles(
                [Roles::ADMIN, Roles::CUSTOMER_SERVICE],
                'task.started',
                'Calibration work started',
                "Engineer {$actor->name} started work on {$request->request_number}.",
                ['request_id' => $request->id, 'request_number' => $request->request_number],
                $actor->id
            );

            return $request;
        });
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    private function resolveOrganizationId(User $actor, array $data): int
    {
        $requested = isset($data['organization_id']) && $data['organization_id'] !== null
            ? (int) $data['organization_id']
            : null;

        if ($actor->isCustomer()) {
            $allowed = $actor->organizationIds();

            if ($requested !== null && ! in_array($requested, $allowed, true)) {
                throw ApiException::forbidden('You may only create calibration requests for your own organization.', 'FORBIDDEN');
            }

            $organizationId = $requested ?? $actor->organization_id;
            if (! $organizationId) {
                throw ValidationException::withMessages(['organization_id' => ['Your user account is not linked to an organization.']]);
            }

            return (int) $organizationId;
        }

        if ($requested === null) {
            throw ValidationException::withMessages(['organization_id' => ['The organization_id field is required.']]);
        }

        if (! Organization::whereKey($requested)->exists()) {
            throw ValidationException::withMessages(['organization_id' => ['The selected organization does not exist.']]);
        }

        return $requested;
    }

    private function nextRequestNumber(): string
    {
        $prefix = 'CR-'.now()->year.'-';
        $count = CalibrationRequest::where('request_number', 'like', $prefix.'%')->lockForUpdate()->count();

        return $prefix.str_pad((string) ($count + 1), 5, '0', STR_PAD_LEFT);
    }

    private function lockRequest(int $id): CalibrationRequest
    {
        return CalibrationRequest::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private function transitionDetails(string $entity, string $current, string $target): array
    {
        return [
            'entity' => $entity,
            'current_status' => $current,
            'target_status' => $target,
            'allowed_transitions' => CalibrationStatus::allowedTransitionsFrom($current),
        ];
    }

    private function notifyRequestCustomers(
        CalibrationRequest $request,
        User $actor,
        string $type,
        string $title,
        string $body,
        array $data = []
    ): void {
        $payload = array_merge([
            'request_id' => $request->id,
            'request_number' => $request->request_number,
        ], $data);

        $this->notifications->notifyOrganizationCustomers(
            $request->organization_id,
            $type,
            $title,
            $body,
            $payload,
            $actor->id
        );

        $requester = $request->requestedBy;
        if ($requester && ! $requester->isCustomer() && $requester->id !== $actor->id) {
            $this->notifications->notify($requester, $type, $title, $body, $payload);
        }
    }
}
