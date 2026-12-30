<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CalibrationRequest;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\User;
use App\Support\EquipmentStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDomainData;
use Tests\TestCase;

class CalibrationRequestTest extends TestCase
{
    use RefreshDatabase;
    use BuildsDomainData;

    private Organization $company;
    private Organization $org;
    private Branch $branch;
    private Equipment $equipment;
    private Equipment $secondEquipment;
    private User $admin;
    private User $ops;
    private User $engineer;
    private User $engineer2;
    private User $reviewer;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('certificates');
        Storage::fake('equipment_documents');

        $this->company = $this->makeCompany();
        $this->org = $this->makeCustomerOrg(['name' => 'Cairo Medical Center']);
        $this->branch = $this->makeBranch($this->org, ['name' => 'Main Hospital']);

        $this->equipment = $this->makeEquipment($this->org, $this->branch, ['name' => 'Patient Monitor', 'serial_number' => 'SN-MON-001']);
        $this->secondEquipment = $this->makeEquipment($this->org, $this->branch, ['name' => 'Defibrillator', 'serial_number' => 'SN-DEF-001']);

        $this->admin = $this->makeAdmin(['organization_id' => $this->company->id]);
        $this->ops = $this->makeOps(['organization_id' => $this->company->id]);
        $this->engineer = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->engineer2 = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->reviewer = $this->makeReviewer(['organization_id' => $this->company->id]);
        $this->customer = $this->makeCustomer($this->org, $this->branch);
    }

    public function test_request_can_be_created_with_multiple_equipment_and_is_listed_with_filters(): void
    {
        Sanctum::actingAs($this->customer);

        $create = $this->postJson('/api/v1/calibration-requests', [
            'branch_id' => $this->branch->id,
            'description' => 'Annual calibration for ICU devices.',
            'priority' => 'HIGH',
            'equipment_ids' => [$this->equipment->id, $this->secondEquipment->id],
        ]);

        $create->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'NEW')
            ->assertJsonPath('data.priority', 'HIGH')
            ->assertJsonPath('data.organization_id', $this->org->id)
            ->assertJsonPath('data.branch.id', $this->branch->id)
            ->assertJsonPath('data.requested_by.id', $this->customer->id)
            ->assertJsonPath('data.items_count', 2)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.appointment', null)
            ->assertJsonPath('data.active_assignment', null)
            ->assertJsonPath('data.reports', []);

        $this->assertMatchesRegularExpression('/^CR-'.now()->year.'-\d{5}$/', $create->json('data.request_number'));
        $id = $create->json('data.id');

        $log = AuditLog::where('action', 'calibration_request.created')->where('auditable_id', $id)->firstOrFail();
        $this->assertSame($this->customer->id, $log->user_id);
        $this->assertSame([$this->equipment->id, $this->secondEquipment->id], $log->new_values['equipment_ids']);

        // Operations and admin are notified about the new request.
        $this->assertDatabaseHas('notifications', ['user_id' => $this->ops->id, 'type' => 'request.created']);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->admin->id, 'type' => 'request.created']);

        // Second request gets the next sequential number.
        $second = $this->postJson('/api/v1/calibration-requests', [
            'branch_id' => $this->branch->id,
            'equipment_ids' => [$this->equipment->id],
        ])->assertStatus(201);
        $this->assertNotSame($create->json('data.request_number'), $second->json('data.request_number'));

        // Put one of the requests into SCHEDULED for filter checks.
        Sanctum::actingAs($this->ops);
        $this->postJson("/api/v1/calibration-requests/{$id}/acknowledge")->assertOk();

        $list = $this->getJson('/api/v1/calibration-requests?status=UNDER_REVIEW')->assertOk();
        $this->assertSame(1, $list->json('meta.total'));
        $this->assertSame($id, $list->json('data.0.id'));

        $this->getJson('/api/v1/calibration-requests?priority=HIGH')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $id);

        $this->getJson('/api/v1/calibration-requests?priority=LOW')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson('/api/v1/calibration-requests?search='.urlencode('ICU devices'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $id);

        $this->getJson('/api/v1/calibration-requests?search='.urlencode($second->json('data.request_number')))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $second->json('data.id'));

        $paged = $this->getJson('/api/v1/calibration-requests?per_page=1&page=1')->assertOk();
        $this->assertCount(1, $paged->json('data'));
        $this->assertSame(2, $paged->json('meta.total'));
        $this->assertSame(2, $paged->json('meta.last_page'));

        $this->getJson('/api/v1/calibration-requests?status=NONSENSE')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    public function test_retired_equipment_and_invalid_payloads_are_rejected(): void
    {
        $retired = $this->makeEquipment($this->org, $this->branch, [
            'name' => 'Retired Ventilator',
            'serial_number' => 'SN-RET-001',
            'equipment_operational_status' => EquipmentStatus::RETIRED,
        ]);

        Sanctum::actingAs($this->customer);

        $this->postJson('/api/v1/calibration-requests', [
            'branch_id' => $this->branch->id,
            'equipment_ids' => [$this->equipment->id, $retired->id],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['equipment_ids']]]);

        $this->assertDatabaseCount('calibration_requests', 0);

        $this->postJson('/api/v1/calibration-requests', [])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['branch_id', 'equipment_ids']]]);

        $this->postJson('/api/v1/calibration-requests', [
            'branch_id' => $this->branch->id,
            'priority' => 'SUPER_URGENT',
            'equipment_ids' => [],
        ])->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['priority', 'equipment_ids']]]);

        // Duplicate equipment ids and non-existent ids fail validation.
        $this->postJson('/api/v1/calibration-requests', [
            'branch_id' => $this->branch->id,
            'equipment_ids' => [$this->equipment->id, $this->equipment->id],
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['equipment_ids.0']]]);

        $this->postJson('/api/v1/calibration-requests', [
            'branch_id' => $this->branch->id,
            'equipment_ids' => [999999],
        ])->assertStatus(422);

        // Only admin, operations and customers may create requests.
        foreach ([$this->engineer, $this->reviewer, $this->makeApprover()] as $user) {
            Sanctum::actingAs($user);
            $this->postJson('/api/v1/calibration-requests', [
                'organization_id' => $this->org->id,
                'branch_id' => $this->branch->id,
                'equipment_ids' => [$this->equipment->id],
            ])->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        }
    }

    public function test_acknowledge_moves_new_to_under_review_and_cannot_be_repeated(): void
    {
        $request = $this->makeRequest($this->customer, $this->branch, [$this->equipment]);

        // Customers and engineers cannot acknowledge.
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/v1/calibration-requests/{$request->id}/acknowledge")->assertStatus(403);

        Sanctum::actingAs($this->engineer);
        $this->postJson("/api/v1/calibration-requests/{$request->id}/acknowledge")->assertStatus(403);

        Sanctum::actingAs($this->ops);
        $ack = $this->postJson("/api/v1/calibration-requests/{$request->id}/acknowledge");
        $ack->assertOk()
            ->assertJsonPath('data.status', 'UNDER_REVIEW')
            ->assertJsonPath('data.acknowledged_by.id', $this->ops->id);
        $this->assertNotNull($ack->json('data.acknowledged_at'));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'calibration_request.acknowledged',
            'auditable_id' => $request->id,
            'user_id' => $this->ops->id,
        ]);

        // The customer who created the request and the requester are notified.
        $this->assertDatabaseHas('notifications', ['user_id' => $this->customer->id, 'type' => 'request.under_review']);

        $repeat = $this->postJson("/api/v1/calibration-requests/{$request->id}/acknowledge");
        $repeat->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION')
            ->assertJsonPath('error.details.entity', 'calibration_request')
            ->assertJsonPath('error.details.current_status', 'UNDER_REVIEW');

        $this->assertSame('UNDER_REVIEW', $request->fresh()->status);
    }

    public function test_schedule_reschedule_and_validation(): void
    {
        $request = $this->makeRequest($this->customer, $this->branch, [$this->equipment]);

        // Cannot schedule a NEW request before it is acknowledged.
        Sanctum::actingAs($this->ops);
        $this->postJson("/api/v1/calibration-requests/{$request->id}/schedule", [
            'scheduled_date' => Carbon::tomorrow()->toDateString(),
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION')
            ->assertJsonPath('error.details.current_status', 'NEW');

        $this->postJson("/api/v1/calibration-requests/{$request->id}/acknowledge")->assertOk();

        // Validation: past date, end before start, bad time format.
        $this->postJson("/api/v1/calibration-requests/{$request->id}/schedule", [
            'scheduled_date' => Carbon::yesterday()->toDateString(),
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['scheduled_date']]]);

        $this->postJson("/api/v1/calibration-requests/{$request->id}/schedule", [
            'scheduled_date' => Carbon::tomorrow()->toDateString(),
            'start_time' => '11:00',
            'end_time' => '10:00',
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['end_time']]]);

        $this->postJson("/api/v1/calibration-requests/{$request->id}/schedule", [
            'scheduled_date' => Carbon::tomorrow()->toDateString(),
            'start_time' => '9am',
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['start_time']]]);

        // Customers and engineers cannot schedule.
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/v1/calibration-requests/{$request->id}/schedule", [
            'scheduled_date' => Carbon::tomorrow()->toDateString(),
        ])->assertStatus(403);

        Sanctum::actingAs($this->ops);
        $firstDate = Carbon::tomorrow()->toDateString();
        $scheduled = $this->postJson("/api/v1/calibration-requests/{$request->id}/schedule", [
            'scheduled_date' => $firstDate,
            'start_time' => '09:30',
            'end_time' => '10:45',
            'location' => 'ICU - 2nd floor',
            'notes' => 'Bring electrical safety analyzer.',
        ]);

        $scheduled->assertOk()
            ->assertJsonPath('data.status', 'SCHEDULED')
            ->assertJsonPath('data.scheduled_date', $firstDate)
            ->assertJsonPath('data.appointment.scheduled_date', $firstDate)
            ->assertJsonPath('data.appointment.start_time', '09:30')
            ->assertJsonPath('data.appointment.end_time', '10:45')
            ->assertJsonPath('data.appointment.location', 'ICU - 2nd floor')
            ->assertJsonPath('data.appointment.status', 'SCHEDULED');

        $firstAppointmentId = $scheduled->json('data.appointment.id');
        $this->assertDatabaseHas('notifications', ['user_id' => $this->customer->id, 'type' => 'request.scheduled']);

        // Rescheduling while SCHEDULED cancels the previous appointment and creates a new one.
        $secondDate = Carbon::today()->addDays(3)->toDateString();
        $rescheduled = $this->postJson("/api/v1/calibration-requests/{$request->id}/schedule", [
            'scheduled_date' => $secondDate,
            'start_time' => '13:00',
            'end_time' => '14:00',
            'location' => 'Biomedical Workshop',
        ]);

        $rescheduled->assertOk()
            ->assertJsonPath('data.status', 'SCHEDULED')
            ->assertJsonPath('data.scheduled_date', $secondDate)
            ->assertJsonPath('data.appointment.scheduled_date', $secondDate)
            ->assertJsonPath('data.appointment.start_time', '13:00');

        $newAppointmentId = $rescheduled->json('data.appointment.id');
        $this->assertNotSame($firstAppointmentId, $newAppointmentId);
        $this->assertDatabaseHas('appointments', ['id' => $firstAppointmentId, 'status' => 'CANCELLED']);
        $this->assertDatabaseHas('appointments', ['id' => $newAppointmentId, 'status' => 'SCHEDULED']);
        $this->assertSame($newAppointmentId, $this->getJson("/api/v1/calibration-requests/{$request->id}")->json('data.appointment.id'));

        $scheduledLog = AuditLog::where('action', 'calibration_request.scheduled')->where('auditable_id', $request->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame($firstDate, $scheduledLog->old_values['scheduled_date']);
        $this->assertSame($secondDate, $scheduledLog->new_values['scheduled_date']);
    }

    public function test_engineer_assignment_rules_and_reassignment(): void
    {
        $request = $this->makeRequest($this->ops, $this->branch, [$this->equipment]);
        Sanctum::actingAs($this->ops);

        // Cannot assign before the request is scheduled.
        $this->postJson("/api/v1/calibration-requests/{$request->id}/assign-engineer", [
            'engineer_id' => $this->engineer->id,
        ])->assertStatus(409)->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION');

        $this->postJson("/api/v1/calibration-requests/{$request->id}/acknowledge")->assertOk();
        $this->postJson("/api/v1/calibration-requests/{$request->id}/schedule", [
            'scheduled_date' => Carbon::tomorrow()->toDateString(),
        ])->assertOk();

        // Non-engineers and inactive engineers are rejected with validation errors.
        $inactiveEngineer = User::factory()->engineer()->inactive()->create(['organization_id' => $this->company->id]);
        foreach ([$this->reviewer, $this->customer, $inactiveEngineer] as $candidate) {
            $this->postJson("/api/v1/calibration-requests/{$request->id}/assign-engineer", [
                'engineer_id' => $candidate->id,
            ])->assertStatus(422)
                ->assertJsonPath('error.code', 'VALIDATION_ERROR')
                ->assertJsonStructure(['error' => ['details' => ['engineer_id']]]);
        }

        $this->postJson("/api/v1/calibration-requests/{$request->id}/assign-engineer", [])
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['engineer_id']]]);

        // Only operations/admin may assign.
        Sanctum::actingAs($this->engineer);
        $this->postJson("/api/v1/calibration-requests/{$request->id}/assign-engineer", [
            'engineer_id' => $this->engineer->id,
        ])->assertStatus(403);

        Sanctum::actingAs($this->ops);
        $assign = $this->postJson("/api/v1/calibration-requests/{$request->id}/assign-engineer", [
            'engineer_id' => $this->engineer->id,
            'notes' => 'Primary engineer.',
        ]);

        $assign->assertOk()
            ->assertJsonPath('data.status', 'SCHEDULED')
            ->assertJsonPath('data.active_assignment.engineer.id', $this->engineer->id)
            ->assertJsonPath('data.active_assignment.notes', 'Primary engineer.');

        $firstAssignmentId = $assign->json('data.active_assignment.id');
        $this->assertDatabaseHas('notifications', ['user_id' => $this->engineer->id, 'type' => 'task.assigned']);

        // Assigning the same engineer again is a conflict.
        $this->postJson("/api/v1/calibration-requests/{$request->id}/assign-engineer", [
            'engineer_id' => $this->engineer->id,
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'ENGINEER_ALREADY_ASSIGNED')
            ->assertJsonPath('error.details.assignment_id', $firstAssignmentId);

        // Reassignment deactivates the previous assignment and notifies the previous engineer.
        $reassign = $this->postJson("/api/v1/calibration-requests/{$request->id}/assign-engineer", [
            'engineer_id' => $this->engineer2->id,
        ]);

        $reassign->assertOk()
            ->assertJsonPath('data.active_assignment.engineer.id', $this->engineer2->id)
            ->assertJsonPath('data.active_assignment.notes', null);

        $this->assertDatabaseHas('engineer_assignments', [
            'id' => $firstAssignmentId,
            'is_active' => false,
        ]);
        $this->assertDatabaseMissing('engineer_assignments', [
            'calibration_request_id' => $request->id,
            'engineer_id' => $this->engineer->id,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->engineer->id, 'type' => 'task.unassigned']);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->engineer2->id, 'type' => 'task.assigned']);

        $log = AuditLog::where('action', 'calibration_request.engineer_assigned')->where('auditable_id', $request->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame($this->engineer->id, $log->old_values['engineer_id']);
        $this->assertSame($this->engineer2->id, $log->new_values['engineer_id']);

        // The previous engineer keeps read-only access to the request as assignment history,
        // but loses every operational permission (task start, report creation).
        Sanctum::actingAs($this->engineer);
        $this->getJson("/api/v1/calibration-requests/{$request->id}")->assertOk();
        $this->getJson("/api/v1/engineer/tasks/{$request->id}")->assertOk();
        $this->postJson("/api/v1/engineer/tasks/{$request->id}/start")->assertStatus(403);
        $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $this->reportPayload($this->equipment))
            ->assertStatus(403);

        // The new engineer is the active assignee and can start the task.
        Sanctum::actingAs($this->engineer2);
        $this->getJson("/api/v1/engineer/tasks/{$request->id}")->assertOk()->assertJsonPath('data.id', $request->id);
        $this->postJson("/api/v1/engineer/tasks/{$request->id}/start")
            ->assertOk()
            ->assertJsonPath('data.status', 'IN_PROGRESS');
    }

    public function test_engineer_starts_task_and_transitions_are_enforced(): void
    {
        $request = $this->makeScheduledRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);

        // Another engineer and the customer cannot start the task.
        Sanctum::actingAs($this->engineer2);
        $this->postJson("/api/v1/engineer/tasks/{$request->id}/start")->assertStatus(403);

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/v1/engineer/tasks/{$request->id}/start")->assertStatus(403);

        Sanctum::actingAs($this->engineer);
        $start = $this->postJson("/api/v1/engineer/tasks/{$request->id}/start");
        $start->assertOk()
            ->assertJsonPath('data.status', 'IN_PROGRESS')
            ->assertJsonPath('data.active_assignment.engineer.id', $this->engineer->id);
        $this->assertNotNull($start->json('data.work_started_at'));

        $this->assertDatabaseHas('audit_logs', ['action' => 'calibration_request.work_started', 'auditable_id' => $request->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->ops->id, 'type' => 'task.started']);

        // Starting again is rejected: the request is no longer SCHEDULED.
        $this->postJson("/api/v1/engineer/tasks/{$request->id}/start")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION')
            ->assertJsonPath('error.details.current_status', 'IN_PROGRESS');

        // Engineer task list only shows the engineers own assignments.
        $this->getJson('/api/v1/engineer/tasks')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $request->id);

        Sanctum::actingAs($this->engineer2);
        $this->getJson('/api/v1/engineer/tasks')->assertOk()->assertJsonPath('meta.total', 0);

        // Admin sees every assigned request and may filter by engineer_id.
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/engineer/tasks?engineer_id='.$this->engineer2->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/engineer/tasks?engineer_id='.$this->engineer->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        // Operations/reviewers cannot use the engineer task endpoints.
        Sanctum::actingAs($this->ops);
        $this->getJson('/api/v1/engineer/tasks')->assertStatus(403);
    }

    public function test_cancellation_rules_by_role_and_status(): void
    {
        // Customer can cancel NEW and UNDER_REVIEW, not SCHEDULED.
        $customerNew = $this->makeRequest($this->customer, $this->branch, [$this->equipment]);
        $customerReview = $this->makeRequest($this->customer, $this->branch, [$this->equipment]);
        $this->requestService()->acknowledge($customerReview, $this->ops);
        $customerScheduled = $this->makeScheduledRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);

        Sanctum::actingAs($this->customer);

        $cancelNew = $this->postJson("/api/v1/calibration-requests/{$customerNew->id}/cancel", [
            'cancellation_reason' => 'Requested by mistake.',
        ]);
        $cancelNew->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.cancellation_reason', 'Requested by mistake.')
            ->assertJsonPath('data.cancelled_by.id', $this->customer->id);
        $this->assertNotNull($cancelNew->json('data.cancelled_at'));

        $this->postJson("/api/v1/calibration-requests/{$customerReview->id}/cancel", [
            'cancellation_reason' => 'Equipment replaced.',
        ])->assertOk()->assertJsonPath('data.status', 'CANCELLED');

        // Customer cannot cancel a SCHEDULED request.
        $this->postJson("/api/v1/calibration-requests/{$customerScheduled->id}/cancel", [
            'cancellation_reason' => 'Changed my mind.',
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION')
            ->assertJsonPath('error.details.current_status', 'SCHEDULED');

        // Cancelling twice is rejected.
        $this->postJson("/api/v1/calibration-requests/{$customerNew->id}/cancel", [
            'cancellation_reason' => 'Again.',
        ])->assertStatus(409)->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION');

        // Reason is required and must have a minimum length.
        $fresh = $this->makeRequest($this->customer, $this->branch, [$this->equipment]);
        $this->postJson("/api/v1/calibration-requests/{$fresh->id}/cancel", [])
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['cancellation_reason']]]);
        $this->postJson("/api/v1/calibration-requests/{$fresh->id}/cancel", ['cancellation_reason' => 'no'])
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['cancellation_reason']]]);

        // Operations can cancel a SCHEDULED request; appointments and assignments are cancelled.
        Sanctum::actingAs($this->ops);
        $cancelScheduled = $this->postJson("/api/v1/calibration-requests/{$customerScheduled->id}/cancel", [
            'cancellation_reason' => 'Customer site closed for renovation.',
        ]);
        $cancelScheduled->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.appointment.status', 'CANCELLED')
            ->assertJsonPath('data.active_assignment', null);

        $this->assertDatabaseHas('appointments', [
            'calibration_request_id' => $customerScheduled->id,
            'status' => 'CANCELLED',
        ]);
        $this->assertDatabaseMissing('engineer_assignments', [
            'calibration_request_id' => $customerScheduled->id,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->engineer->id, 'type' => 'task.cancelled']);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->customer->id, 'type' => 'request.cancelled']);

        // Requests that are already in progress cannot be cancelled by operations either.
        $inProgress = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);
        $this->postJson("/api/v1/calibration-requests/{$inProgress->id}/cancel", [
            'cancellation_reason' => 'Too late.',
        ])->assertStatus(409)->assertJsonPath('error.code', 'INVALID_STATE_TRANSITION');

        // Engineers and reviewers cannot cancel at all.
        Sanctum::actingAs($this->engineer);
        $this->postJson("/api/v1/calibration-requests/{$inProgress->id}/cancel", [
            'cancellation_reason' => 'Not allowed.',
        ])->assertStatus(403);
    }

    public function test_show_and_list_enforce_organization_and_assignment_scope(): void
    {
        $request = $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment], $this->customer);

        // The customer sees the request with the equipment summary.
        Sanctum::actingAs($this->customer);
        $this->getJson("/api/v1/calibration-requests/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $request->id)
            ->assertJsonPath('data.request_number', $request->request_number)
            ->assertJsonPath('data.items.0.equipment.id', $this->equipment->id)
            ->assertJsonPath('data.items.0.equipment.name', 'Patient Monitor')
            ->assertJsonPath('data.active_assignment.engineer.id', $this->engineer->id)
            ->assertJsonPath('data.appointment.scheduled_date', Carbon::today()->toDateString())
            ->assertJsonStructure(['data' => ['id', 'request_number', 'organization', 'branch', 'requested_by', 'status', 'appointment', 'active_assignment', 'items', 'reports', 'certificates', 'created_at', 'updated_at']]);

        // A customer from another organization gets 403 and an empty list.
        $otherOrg = $this->makeCustomerOrg(['name' => 'Other Clinic']);
        $otherBranch = $this->makeBranch($otherOrg);
        $outsider = $this->makeCustomer($otherOrg, $otherBranch);

        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/calibration-requests/{$request->id}")->assertStatus(403);
        $this->getJson('/api/v1/calibration-requests')->assertOk()->assertJsonPath('meta.total', 0);

        // Unassigned engineers cannot view the request; the assigned engineer can.
        Sanctum::actingAs($this->engineer2);
        $this->getJson("/api/v1/calibration-requests/{$request->id}")->assertStatus(403);
        $this->getJson('/api/v1/calibration-requests')->assertOk()->assertJsonPath('meta.total', 0);

        Sanctum::actingAs($this->engineer);
        $this->getJson("/api/v1/calibration-requests/{$request->id}")->assertOk()->assertJsonPath('data.id', $request->id);
        $this->getJson('/api/v1/calibration-requests')->assertOk()->assertJsonPath('meta.total', 1);

        // Staff can filter by branch, organization and scheduled date range.
        Sanctum::actingAs($this->reviewer);
        $this->getJson("/api/v1/calibration-requests?organization_id={$this->org->id}&branch_id={$this->branch->id}")
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/calibration-requests?scheduled_from='.Carbon::today()->toDateString().'&scheduled_to='.Carbon::today()->toDateString())
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/calibration-requests?scheduled_from='.Carbon::tomorrow()->toDateString())
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/calibration-requests?status=IN_PROGRESS')
            ->assertOk()->assertJsonPath('meta.total', 1);
    }
}
