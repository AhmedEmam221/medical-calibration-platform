<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDomainData;
use Tests\TestCase;

class OrganizationIsolationTest extends TestCase
{
    use RefreshDatabase;
    use BuildsDomainData;

    private Organization $company;
    private Organization $orgA;
    private Organization $orgB;
    private Branch $branchA;
    private Branch $branchB;
    private Equipment $equipmentA;
    private Equipment $equipmentB;
    private User $ops;
    private User $reviewer;
    private User $approver;
    private User $engineerA;
    private User $engineerB;
    private User $customerA;
    private User $customerB;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('certificates');
        Storage::fake('equipment_documents');

        $this->company = $this->makeCompany();
        $this->orgA = $this->makeCustomerOrg(['name' => 'Cairo Medical Center']);
        $this->orgB = $this->makeCustomerOrg(['name' => 'Alexandria Diagnostics Lab']);

        $this->branchA = $this->makeBranch($this->orgA, ['name' => 'Main Hospital']);
        $this->branchB = $this->makeBranch($this->orgB, ['name' => 'Main Laboratory']);

        $this->equipmentA = $this->makeEquipment($this->orgA, $this->branchA, ['name' => 'Monitor A']);
        $this->equipmentB = $this->makeEquipment($this->orgB, $this->branchB, ['name' => 'Analyzer B']);

        $this->ops = $this->makeOps(['organization_id' => $this->company->id]);
        $this->reviewer = $this->makeReviewer(['organization_id' => $this->company->id]);
        $this->approver = $this->makeApprover(['organization_id' => $this->company->id]);
        $this->engineerA = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->engineerB = $this->makeEngineer(['organization_id' => $this->company->id]);

        $this->customerA = $this->makeCustomer($this->orgA, $this->branchA, ['email' => 'customer-a@example.test']);
        $this->customerB = $this->makeCustomer($this->orgB, $this->branchB, ['email' => 'customer-b@example.test']);
    }

    public function test_customers_only_list_records_belonging_to_their_organization(): void
    {
        $reportA = $this->certifyEquipment($this->ops, $this->engineerA, $this->reviewer, $this->approver, $this->branchA, $this->equipmentA);
        $reportB = $this->certifyEquipment($this->ops, $this->engineerB, $this->reviewer, $this->approver, $this->branchB, $this->equipmentB);

        Sanctum::actingAs($this->customerA);

        $organizations = $this->getJson('/api/v1/organizations')->assertOk();
        $this->assertSame(1, $organizations->json('meta.total'));
        $this->assertSame([$this->orgA->id], array_column($organizations->json('data'), 'id'));

        $branches = $this->getJson('/api/v1/branches')->assertOk();
        $this->assertSame([$this->branchA->id], array_column($branches->json('data'), 'id'));

        $equipment = $this->getJson('/api/v1/equipment')->assertOk();
        $this->assertSame([$this->equipmentA->id], array_column($equipment->json('data'), 'id'));

        $requests = $this->getJson('/api/v1/calibration-requests')->assertOk();
        $this->assertSame(1, $requests->json('meta.total'));
        $this->assertSame($this->orgA->id, $requests->json('data.0.organization_id'));

        $reports = $this->getJson('/api/v1/reports')->assertOk();
        $this->assertSame([$reportA->id], array_column($reports->json('data'), 'id'));

        $certificates = $this->getJson('/api/v1/certificates')->assertOk();
        $this->assertSame(1, $certificates->json('meta.total'));
        $this->assertSame($reportA->certificate->certificate_number, $certificates->json('data.0.certificate_number'));

        // Filtering by another organization id never widens the scope.
        $this->getJson('/api/v1/calibration-requests?organization_id='.$this->orgB->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/equipment?organization_id='.$this->orgB->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/reports?calibration_request_id='.$reportB->calibration_request_id)
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/certificates?organization_id='.$this->orgB->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        // The second customer sees only their own organization's records.
        Sanctum::actingAs($this->customerB);

        $requestsB = $this->getJson('/api/v1/calibration-requests')->assertOk();
        $this->assertSame(1, $requestsB->json('meta.total'));
        $this->assertSame($this->orgB->id, $requestsB->json('data.0.organization_id'));

        $certificatesB = $this->getJson('/api/v1/certificates')->assertOk();
        $this->assertSame($reportB->certificate->certificate_number, $certificatesB->json('data.0.certificate_number'));
    }

    public function test_customers_cannot_access_records_of_another_organization(): void
    {
        $reportA = $this->certifyEquipment($this->ops, $this->engineerA, $this->reviewer, $this->approver, $this->branchA, $this->equipmentA);
        $reportB = $this->certifyEquipment($this->ops, $this->engineerB, $this->reviewer, $this->approver, $this->branchB, $this->equipmentB);

        $certB = $reportB->certificate;

        Sanctum::actingAs($this->customerA);

        $this->getJson('/api/v1/organizations/'.$this->orgB->id)->assertStatus(403);
        $this->getJson('/api/v1/branches/'.$this->branchB->id)->assertStatus(403);
        $this->getJson('/api/v1/equipment/'.$this->equipmentB->id)->assertStatus(403);
        $this->getJson('/api/v1/equipment/'.$this->equipmentB->id.'/calibration-history')->assertStatus(403);
        $this->getJson('/api/v1/equipment/'.$this->equipmentB->id.'/documents')->assertStatus(403);
        $this->getJson('/api/v1/calibration-requests/'.$reportB->calibration_request_id)->assertStatus(403);
        $this->getJson('/api/v1/reports/'.$reportB->id)->assertStatus(403);
        $this->getJson('/api/v1/certificates/'.$certB->id)->assertStatus(403);
        $this->getJson('/api/v1/certificates/'.$certB->id.'/download')->assertStatus(403);

        foreach ([
            '/api/v1/organizations/'.$this->orgB->id,
            '/api/v1/equipment/'.$this->equipmentB->id,
            '/api/v1/certificates/'.$certB->id,
        ] as $url) {
            $this->getJson($url)->assertJsonPath('error.code', 'FORBIDDEN');
        }

        // Own records remain accessible.
        $this->getJson('/api/v1/organizations/'.$this->orgA->id)->assertOk();
        $this->getJson('/api/v1/branches/'.$this->branchA->id)->assertOk();
        $this->getJson('/api/v1/equipment/'.$this->equipmentA->id)->assertOk();
        $this->getJson('/api/v1/equipment/'.$this->equipmentA->id.'/calibration-history')->assertOk();
        $this->getJson('/api/v1/calibration-requests/'.$reportA->calibration_request_id)->assertOk();
        $this->getJson('/api/v1/reports/'.$reportA->id)->assertOk();
        $this->getJson('/api/v1/certificates/'.$reportA->certificate->id)->assertOk();
    }

    public function test_customer_request_creation_cannot_cross_organization_boundaries(): void
    {
        Sanctum::actingAs($this->customerA);

        // Explicitly naming another organization is forbidden.
        $this->postJson('/api/v1/calibration-requests', [
            'organization_id' => $this->orgB->id,
            'branch_id' => $this->branchB->id,
            'equipment_ids' => [$this->equipmentB->id],
        ])->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        // A branch of another organization is rejected by validation.
        $this->postJson('/api/v1/calibration-requests', [
            'branch_id' => $this->branchB->id,
            'equipment_ids' => [$this->equipmentA->id],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['branch_id']]]);

        // Equipment of another organization is rejected by validation.
        $this->postJson('/api/v1/calibration-requests', [
            'branch_id' => $this->branchA->id,
            'equipment_ids' => [$this->equipmentB->id],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['equipment_ids']]]);

        // The customer's own organization is assigned automatically when organization_id is omitted.
        $ok = $this->postJson('/api/v1/calibration-requests', [
            'branch_id' => $this->branchA->id,
            'equipment_ids' => [$this->equipmentA->id],
            'description' => 'Own request',
            'priority' => 'NORMAL',
        ])->assertStatus(201);
        $this->assertSame($this->orgA->id, $ok->json('data.organization_id'));
        $this->assertSame($this->customerA->id, $ok->json('data.requested_by.id'));
        $this->assertSame('NEW', $ok->json('data.status'));

        // Staff must supply an organization and its branch/equipment must match.
        Sanctum::actingAs($this->ops);

        $this->postJson('/api/v1/calibration-requests', [
            'branch_id' => $this->branchA->id,
            'equipment_ids' => [$this->equipmentA->id],
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['organization_id']]]);

        $this->postJson('/api/v1/calibration-requests', [
            'organization_id' => $this->orgA->id,
            'branch_id' => $this->branchB->id,
            'equipment_ids' => [$this->equipmentA->id],
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['branch_id']]]);

        $this->postJson('/api/v1/calibration-requests', [
            'organization_id' => $this->orgA->id,
            'branch_id' => $this->branchA->id,
            'equipment_ids' => [$this->equipmentB->id],
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['equipment_ids']]]);

        $created = $this->postJson('/api/v1/calibration-requests', [
            'organization_id' => $this->orgB->id,
            'branch_id' => $this->branchB->id,
            'equipment_ids' => [$this->equipmentB->id],
            'description' => 'Created by operations for customer B',
        ])->assertStatus(201);
        $this->assertSame($this->orgB->id, $created->json('data.organization_id'));
    }

    public function test_customer_cannot_cancel_another_organizations_request(): void
    {
        $requestB = $this->makeRequest($this->ops, $this->branchB, [$this->equipmentB]);

        Sanctum::actingAs($this->customerA);
        $this->postJson("/api/v1/calibration-requests/{$requestB->id}/cancel", ['cancellation_reason' => 'Not mine to cancel'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
        $this->assertSame('NEW', $requestB->fresh()->status);

        // The owning customer can cancel while the request is still NEW.
        $requestA = $this->makeRequest($this->customerA, $this->branchA, [$this->equipmentA]);
        $this->postJson("/api/v1/calibration-requests/{$requestA->id}/cancel", ['cancellation_reason' => 'No longer needed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.cancellation_reason', 'No longer needed')
            ->assertJsonPath('data.cancelled_by.id', $this->customerA->id);
    }

    public function test_field_engineers_only_see_work_and_devices_they_are_assigned_to(): void
    {
        $requestA = $this->makeInProgressRequest($this->ops, $this->engineerA, $this->branchA, [$this->equipmentA]);
        $requestB = $this->makeInProgressRequest($this->ops, $this->engineerB, $this->branchB, [$this->equipmentB]);

        $reportA = $this->makeDraftReport($requestA, $this->engineerA, $this->equipmentA);
        $reportB = $this->makeDraftReport($requestB, $this->engineerB, $this->equipmentB);

        Sanctum::actingAs($this->engineerA);

        $tasks = $this->getJson('/api/v1/engineer/tasks')->assertOk();
        $this->assertSame(1, $tasks->json('meta.total'));
        $this->assertSame($requestA->id, $tasks->json('data.0.id'));

        $requests = $this->getJson('/api/v1/calibration-requests')->assertOk();
        $this->assertSame([$requestA->id], array_column($requests->json('data'), 'id'));

        $equipment = $this->getJson('/api/v1/equipment')->assertOk();
        $this->assertSame([$this->equipmentA->id], array_column($equipment->json('data'), 'id'));

        $branches = $this->getJson('/api/v1/branches')->assertOk();
        $this->assertSame([$this->branchA->id], array_column($branches->json('data'), 'id'));

        $reports = $this->getJson('/api/v1/reports')->assertOk();
        $this->assertSame([$reportA->id], array_column($reports->json('data'), 'id'));

        // Everything that belongs to the other engineer is off limits.
        $this->getJson("/api/v1/engineer/tasks/{$requestB->id}")->assertStatus(403);
        $this->postJson("/api/v1/engineer/tasks/{$requestB->id}/start")->assertStatus(403);
        $this->getJson("/api/v1/calibration-requests/{$requestB->id}")->assertStatus(403);
        $this->getJson("/api/v1/equipment/{$this->equipmentB->id}")->assertStatus(403);
        $this->getJson("/api/v1/equipment/{$this->equipmentB->id}/calibration-history")->assertStatus(403);
        $this->getJson("/api/v1/equipment/{$this->equipmentB->id}/documents")->assertStatus(403);
        $this->getJson("/api/v1/branches/{$this->branchB->id}")->assertStatus(403);
        $this->getJson("/api/v1/reports/{$reportB->id}")->assertStatus(403);
        $this->putJson("/api/v1/reports/{$reportB->id}/draft", $this->reportPayload($this->equipmentB))->assertStatus(403);
        $this->postJson("/api/v1/reports/{$reportB->id}/submit")->assertStatus(403);

        // Own task and own device remain accessible; the author can submit their report.
        $this->getJson("/api/v1/engineer/tasks/{$requestA->id}")->assertOk()->assertJsonPath('data.id', $requestA->id);
        $this->getJson("/api/v1/equipment/{$this->equipmentA->id}")->assertOk();
        $this->getJson("/api/v1/equipment/{$this->equipmentA->id}/calibration-history")->assertOk();
        $this->getJson("/api/v1/reports/{$reportA->id}")->assertOk();
        $this->postJson("/api/v1/reports/{$reportA->id}/submit")->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
    }

    public function test_customers_never_see_draft_or_returned_reports(): void
    {
        $request = $this->makeInProgressRequest($this->ops, $this->engineerA, $this->branchA, [$this->equipmentA], $this->customerA);
        $report = $this->makeDraftReport($request, $this->engineerA, $this->equipmentA);

        Sanctum::actingAs($this->customerA);

        $this->getJson('/api/v1/reports')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson("/api/v1/reports/{$report->id}")->assertStatus(403);
        $detail = $this->getJson("/api/v1/calibration-requests/{$request->id}")->assertOk();
        $this->assertSame([], $detail->json('data.reports'));
        $this->assertSame(1, $detail->json('data.items_count'));

        // Once submitted the report becomes visible to the customer organization.
        Sanctum::actingAs($this->engineerA);
        $this->postJson("/api/v1/reports/{$report->id}/submit", ['idempotency_key' => 'visibility-1'])
            ->assertOk()
            ->assertJsonPath('data.status', 'SUBMITTED');

        Sanctum::actingAs($this->customerA);
        $this->getJson('/api/v1/reports')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson("/api/v1/reports/{$report->id}")->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
        $detail = $this->getJson("/api/v1/calibration-requests/{$request->id}")->assertOk();
        $this->assertCount(1, $detail->json('data.reports'));
        $this->assertSame($report->id, $detail->json('data.reports.0.id'));

        // After a return for correction the report is hidden from the customer again.
        Sanctum::actingAs($this->reviewer);
        $this->postJson("/api/v1/reports/{$report->id}/start-review")->assertOk();
        $this->postJson("/api/v1/reports/{$report->id}/review", ['decision' => 'return', 'comments' => 'Needs a correction.'])
            ->assertOk();

        Sanctum::actingAs($this->customerA);
        $this->getJson('/api/v1/reports')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson("/api/v1/reports/{$report->id}")->assertStatus(403);
        $detail = $this->getJson("/api/v1/calibration-requests/{$request->id}")->assertOk();
        $this->assertSame('RETURNED_FOR_CORRECTION', $detail->json('data.status'));
        $this->assertSame([], $detail->json('data.reports'));
    }
}
