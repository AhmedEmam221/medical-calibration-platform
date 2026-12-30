<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDomainData;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;
    use BuildsDomainData;

    private Organization $company;
    private Organization $customerOrg;
    private \App\Models\Branch $branch;
    private EquipmentCategory $category;
    private Equipment $equipment;
    private User $admin;
    private User $ops;
    private User $engineer1;
    private User $engineer2;
    private User $reviewer;
    private User $approver;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->makeCompany();
        $this->customerOrg = $this->makeCustomerOrg();
        $this->branch = $this->makeBranch($this->customerOrg);
        $this->category = $this->makeCategory();
        $this->equipment = $this->makeEquipment($this->customerOrg, $this->branch, ['category_id' => $this->category->id]);

        $this->admin = $this->makeAdmin(['organization_id' => $this->company->id]);
        $this->ops = $this->makeOps(['organization_id' => $this->company->id]);
        $this->engineer1 = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->engineer2 = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->reviewer = $this->makeReviewer(['organization_id' => $this->company->id]);
        $this->approver = $this->makeApprover(['organization_id' => $this->company->id]);
        $this->customer = $this->makeCustomer($this->customerOrg, $this->branch);
    }

    public function test_dashboards_are_strictly_role_specific(): void
    {
        $expectations = [
            [$this->admin, 200, 403, 403],
            [$this->ops, 403, 403, 403],
            [$this->customer, 403, 200, 403],
            [$this->engineer1, 403, 403, 200],
            [$this->reviewer, 403, 403, 403],
            [$this->approver, 403, 403, 403],
        ];

        foreach ($expectations as [$user, $adminStatus, $customerStatus, $engineerStatus]) {
            Sanctum::actingAs($user);

            $this->getJson('/api/v1/dashboard/admin')
                ->assertStatus($adminStatus)
                ->assertJsonPath('success', $adminStatus === 200);

            $this->getJson('/api/v1/dashboard/customer')
                ->assertStatus($customerStatus);

            $this->getJson('/api/v1/dashboard/engineer')
                ->assertStatus($engineerStatus);
        }

        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/dashboard/admin')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN')
            ->assertJsonPath('error.details.required_roles.0', 'admin');
    }

    public function test_customer_cannot_use_staff_management_endpoints(): void
    {
        Sanctum::actingAs($this->customer);

        $this->postJson('/api/v1/organizations', ['name' => 'Rogue Org', 'type' => 'customer'])
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->postJson('/api/v1/branches', ['organization_id' => $this->customerOrg->id, 'name' => 'Rogue Branch'])
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->postJson('/api/v1/equipment-categories', ['name' => 'Rogue Category'])
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->postJson('/api/v1/equipment', [
            'organization_id' => $this->customerOrg->id,
            'branch_id' => $this->branch->id,
            'category_id' => $this->category->id,
            'name' => 'Rogue Device',
            'serial_number' => 'ROGUE-1',
        ])->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->putJson('/api/v1/equipment/'.$this->equipment->id, ['name' => 'Renamed by customer'])
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->putJson('/api/v1/organizations/'.$this->customerOrg->id, ['name' => 'Renamed by customer'])
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->putJson('/api/v1/branches/'.$this->branch->id, ['name' => 'Renamed by customer'])
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->putJson('/api/v1/equipment-categories/'.$this->category->id, ['name' => 'Renamed by customer'])
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->assertDatabaseMissing('organizations', ['name' => 'Rogue Org']);
        $this->assertDatabaseMissing('equipment', ['name' => 'Rogue Device']);
        $this->assertDatabaseHas('equipment', ['id' => $this->equipment->id, 'name' => $this->equipment->name]);
    }

    public function test_engineers_reviewers_and_approvers_cannot_manage_equipment_or_organizations(): void
    {
        $payload = [
            'organization_id' => $this->customerOrg->id,
            'branch_id' => $this->branch->id,
            'category_id' => $this->category->id,
            'name' => 'New Monitor',
            'serial_number' => 'NEW-SN-001',
        ];

        foreach ([$this->engineer1, $this->reviewer, $this->approver] as $user) {
            Sanctum::actingAs($user);

            $this->postJson('/api/v1/equipment', $payload)->assertStatus(403);
            $this->putJson('/api/v1/equipment/'.$this->equipment->id, ['name' => 'Nope'])->assertStatus(403);
            $this->postJson('/api/v1/organizations', ['name' => 'Nope', 'type' => 'customer'])->assertStatus(403);
            $this->postJson('/api/v1/branches', ['organization_id' => $this->customerOrg->id, 'name' => 'Nope'])->assertStatus(403);
            $this->postJson('/api/v1/equipment-categories', ['name' => 'Nope'])->assertStatus(403);
        }

        $this->assertDatabaseMissing('equipment', ['name' => 'New Monitor']);
        $this->assertSame(1, Equipment::count());

        // Customer service and admin are allowed to manage equipment.
        Sanctum::actingAs($this->ops);
        $this->postJson('/api/v1/equipment-categories', ['name' => 'Infusion Pumps'])->assertStatus(201);
        $this->postJson('/api/v1/equipment', $payload)
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'New Monitor')
            ->assertJsonPath('data.serial_number', 'NEW-SN-001');

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/equipment', array_merge($payload, ['serial_number' => 'NEW-SN-002']))
            ->assertStatus(201);
    }

    public function test_field_engineers_cannot_use_review_or_approval_endpoints(): void
    {
        $request = $this->makeInProgressRequest($this->ops, $this->engineer1, $this->branch, [$this->equipment]);
        $report = $this->makeSubmittedReport($request, $this->engineer1, $this->equipment);

        foreach ([$this->engineer1, $this->engineer2] as $engineer) {
            Sanctum::actingAs($engineer);

            $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
            $this->postJson("/api/v1/reports/{$report->id}/review", ['decision' => 'approve'])->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
            $this->postJson("/api/v1/reports/{$report->id}/final-approval", ['decision' => 'approve'])->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        }

        // Final approver cannot claim a technical review; technical reviewer cannot give final approval.
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        $this->postJson("/api/v1/reports/{$report->id}/review", ['decision' => 'approve'])->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertStatus(200);
        $this->postJson("/api/v1/reports/{$report->id}/review", ['decision' => 'approve'])->assertStatus(200);
        $this->postJson("/api/v1/reports/{$report->id}/final-approval", ['decision' => 'approve'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->assertDatabaseCount('certificate_records', 0);
        $this->assertSame('TECHNICALLY_APPROVED', $report->fresh()->status);
    }

    public function test_an_author_cannot_review_or_approve_their_own_report(): void
    {
        // An admin may create and submit a report; the service forbids them from reviewing it.
        $request = $this->makeInProgressRequest($this->ops, $this->engineer1, $this->branch, [$this->equipment]);

        Sanctum::actingAs($this->admin);
        $created = $this->postJson("/api/v1/calibration-requests/{$request->id}/reports", $this->reportPayload($this->equipment))
            ->assertStatus(201);
        $reportId = $created->json('data.id');
        $this->assertSame($this->admin->id, $created->json('data.engineer_id'));

        $this->postJson("/api/v1/reports/{$reportId}/submit")->assertStatus(200);

        $this->postJson("/api/v1/reports/{$reportId}/start-review")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'SELF_APPROVAL_FORBIDDEN');
    }

    public function test_final_approval_must_be_performed_by_a_different_person_than_technical_approval(): void
    {
        $request = $this->makeInProgressRequest($this->ops, $this->engineer1, $this->branch, [$this->equipment]);
        $report = $this->makeSubmittedReport($request, $this->engineer1, $this->equipment);

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertStatus(200);
        $this->postJson("/api/v1/reports/{$report->id}/review", ['decision' => 'approve', 'comments' => 'Technically acceptable.'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'TECHNICALLY_APPROVED');

        // The same admin (who may otherwise give final approval) is blocked by separation of duties.
        $this->postJson("/api/v1/reports/{$report->id}/final-approval", ['decision' => 'approve'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'SEPARATION_OF_DUTIES_VIOLATION');

        $this->assertDatabaseCount('certificate_records', 0);
        $this->assertSame('TECHNICALLY_APPROVED', $report->fresh()->status);

        // A different authorised approver can complete the final approval.
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/reports/{$report->id}/final-approval", ['decision' => 'approve', 'comments' => 'Approved for release.'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'CERTIFICATE_ISSUED');
    }

    public function test_review_decisions_and_correction_loops_are_visible_in_the_audit_trail(): void
    {
        $request = $this->makeInProgressRequest($this->ops, $this->engineer1, $this->branch, [$this->equipment]);
        $report = $this->makeSubmittedReport($request, $this->engineer1, $this->equipment);

        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertStatus(200);
        $this->postJson("/api/v1/reports/{$report->id}/review", [
            'decision' => 'return',
            'comments' => 'Please correct the output power tolerance and resubmit.',
        ])->assertStatus(200)->assertJsonPath('data.status', 'RETURNED_FOR_CORRECTION');

        $this->assertDatabaseHas('report_reviews', [
            'calibration_report_id' => $report->id,
            'stage' => 'TECHNICAL',
            'decision' => 'RETURNED',
            'reviewer_id' => $this->reviewer->id,
            'comments' => 'Please correct the output power tolerance and resubmit.',
        ]);

        $this->assertDatabaseHas('audit_logs', ['action' => 'report.returned_for_correction', 'auditable_id' => $report->id, 'user_id' => $this->reviewer->id]);

        // Engineer corrects the report, resubmits and the reviewer approves the new version.
        Sanctum::actingAs($this->engineer1);
        $this->putJson("/api/v1/reports/{$report->id}/draft", $this->reportPayload($this->equipment, [
            'summary' => 'Corrected tolerance range and re-measured output power.',
        ]))->assertStatus(200);

        $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'resubmit-1'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'SUBMITTED');

        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertStatus(200);
        $this->postJson("/api/v1/reports/{$report->id}/review", ['decision' => 'approve', 'comments' => 'Correction verified.'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'TECHNICALLY_APPROVED');

        $this->assertDatabaseHas('report_reviews', [
            'calibration_report_id' => $report->id,
            'stage' => 'TECHNICAL',
            'decision' => 'APPROVED',
            'reviewer_id' => $this->reviewer->id,
            'comments' => 'Correction verified.',
        ]);

        $reviews = $report->fresh()->reviews;
        $this->assertCount(2, $reviews);
    }

    public function test_audit_logs_are_admin_only(): void
    {
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/audit-logs')->assertOk()->assertJsonStructure(['data', 'meta' => ['current_page', 'per_page', 'total']]);

        foreach ([$this->ops, $this->engineer1, $this->reviewer, $this->approver, $this->customer] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/audit-logs')
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'FORBIDDEN');
        }
    }
}
