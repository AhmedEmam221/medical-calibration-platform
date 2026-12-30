<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDomainData;
use Tests\TestCase;

class EquipmentTest extends TestCase
{
    use RefreshDatabase;
    use BuildsDomainData;

    private Organization $company;
    private Organization $org;
    private Organization $otherOrg;
    private Branch $branch;
    private Branch $otherBranch;
    private EquipmentCategory $category;
    private EquipmentCategory $otherCategory;
    private Equipment $equipment;
    private User $ops;
    private User $engineer;
    private User $otherEngineer;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('certificates');
        Storage::fake('equipment_documents');

        $this->company = $this->makeCompany();
        $this->org = $this->makeCustomerOrg(['name' => 'Cairo Medical Center']);
        $this->otherOrg = $this->makeCustomerOrg(['name' => 'Alexandria Diagnostics Lab']);

        $this->branch = $this->makeBranch($this->org, ['name' => 'Main Hospital']);
        $this->otherBranch = $this->makeBranch($this->otherOrg, ['name' => 'Main Laboratory']);

        $this->category = $this->makeCategory(['name' => 'Patient Monitors']);
        $this->otherCategory = $this->makeCategory(['name' => 'Infusion Pumps']);

        $this->equipment = $this->makeEquipment($this->org, $this->branch, [
            'category_id' => $this->category->id,
            'name' => 'Existing Monitor',
            'serial_number' => 'SN-EXISTING-001',
        ]);

        $this->ops = $this->makeOps(['organization_id' => $this->company->id]);
        $this->engineer = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->otherEngineer = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->customer = $this->makeCustomer($this->org, $this->branch);
    }

    public function test_staff_can_create_update_and_view_equipment(): void
    {
        Sanctum::actingAs($this->ops);

        $create = $this->postJson('/api/v1/equipment', [
            'organization_id' => $this->org->id,
            'branch_id' => $this->branch->id,
            'category_id' => $this->otherCategory->id,
            'name' => 'Infusion Pump IP-200',
            'manufacturer' => 'B. Braun',
            'model' => 'Infusomat Space',
            'serial_number' => 'SN-NEW-200',
            'asset_tag' => 'AST-200',
            'calibration_interval_months' => 6,
            'last_calibration_date' => now()->subDays(30)->toDateString(),
            'next_calibration_due_date' => now()->addDays(150)->toDateString(),
            'equipment_operational_status' => 'operational',
            'notes' => 'ICU equipment room.',
        ]);

        $create->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Infusion Pump IP-200')
            ->assertJsonPath('data.serial_number', 'SN-NEW-200')
            ->assertJsonPath('data.calibration_interval_months', 6)
            ->assertJsonPath('data.equipment_operational_status', 'operational')
            ->assertJsonPath('data.organization.id', $this->org->id)
            ->assertJsonPath('data.branch.id', $this->branch->id)
            ->assertJsonPath('data.category.id', $this->otherCategory->id)
            ->assertJsonPath('data.documents_count', 0)
            ->assertJsonPath('data.is_calibration_overdue', false);

        $id = $create->json('data.id');
        $this->assertSame(now()->subDays(30)->toDateString(), $create->json('data.last_calibration_date'));
        $this->assertSame(now()->addDays(150)->toDateString(), $create->json('data.next_calibration_due_date'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'equipment.created', 'auditable_id' => $id, 'user_id' => $this->ops->id]);

        $update = $this->putJson('/api/v1/equipment/'.$id, [
            'name' => 'Infusion Pump IP-200 (ICU)',
            'equipment_operational_status' => 'maintenance',
        ]);
        $update->assertOk()
            ->assertJsonPath('data.name', 'Infusion Pump IP-200 (ICU)')
            ->assertJsonPath('data.equipment_operational_status', 'maintenance')
            ->assertJsonPath('data.serial_number', 'SN-NEW-200');

        $log = \App\Models\AuditLog::where('action', 'equipment.updated')->where('auditable_id', $id)->firstOrFail();
        $this->assertSame('Infusion Pump IP-200', $log->old_values['name']);
        $this->assertSame('operational', $log->old_values['equipment_operational_status']);
        $this->assertSame('Infusion Pump IP-200 (ICU)', $log->new_values['name']);
        $this->assertSame('maintenance', $log->new_values['equipment_operational_status']);

        $this->patchJson('/api/v1/equipment/'.$id, ['notes' => 'Updated note.'])
            ->assertOk()
            ->assertJsonPath('data.notes', 'Updated note.')
            ->assertJsonPath('data.name', 'Infusion Pump IP-200 (ICU)');

        $this->getJson('/api/v1/equipment/'.$id)
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonStructure(['data' => ['id', 'name', 'serial_number', 'organization', 'branch', 'category', 'documents_count', 'documents']]);
    }

    public function test_equipment_validation_rules(): void
    {
        Sanctum::actingAs($this->ops);

        $this->postJson('/api/v1/equipment', [])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['organization_id', 'branch_id', 'category_id', 'name', 'serial_number']]]);

        $base = [
            'organization_id' => $this->org->id,
            'branch_id' => $this->branch->id,
            'category_id' => $this->category->id,
            'name' => 'Validation Device',
            'serial_number' => 'SN-VALID-001',
        ];

        // Serial numbers are unique per organization, not globally.
        $this->postJson('/api/v1/equipment', array_merge($base, ['serial_number' => 'SN-EXISTING-001']))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['serial_number']]]);

        $this->postJson('/api/v1/equipment', array_merge($base, [
            'organization_id' => $this->otherOrg->id,
            'branch_id' => $this->otherBranch->id,
            'serial_number' => 'SN-EXISTING-001',
        ]))->assertStatus(201);

        // Branch must belong to the same organization.
        $this->postJson('/api/v1/equipment', array_merge($base, ['branch_id' => $this->otherBranch->id]))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['branch_id']]]);

        // Due date cannot precede the last calibration date.
        $this->postJson('/api/v1/equipment', array_merge($base, [
            'last_calibration_date' => now()->subDays(5)->toDateString(),
            'next_calibration_due_date' => now()->subDays(10)->toDateString(),
        ]))->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['next_calibration_due_date']]]);

        // Last calibration date cannot be in the future.
        $this->postJson('/api/v1/equipment', array_merge($base, [
            'last_calibration_date' => now()->addDay()->toDateString(),
        ]))->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['last_calibration_date']]]);

        // Unknown operational status is rejected.
        $this->postJson('/api/v1/equipment', array_merge($base, ['equipment_operational_status' => 'broken']))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['equipment_operational_status']]]);

        // Update validation: duplicate serial and cross-organization branch move.
        $this->postJson('/api/v1/equipment', $base)->assertStatus(201);
        $second = $this->postJson('/api/v1/equipment', array_merge($base, ['serial_number' => 'SN-VALID-002']))->assertStatus(201);

        $this->putJson('/api/v1/equipment/'.$second->json('data.id'), ['serial_number' => 'SN-VALID-001'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['serial_number']]]);

        $this->putJson('/api/v1/equipment/'.$second->json('data.id'), ['branch_id' => $this->otherBranch->id])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['branch_id']]]);
    }

    public function test_equipment_listing_filters_search_and_pagination(): void
    {
        $overdue = $this->makeEquipment($this->org, $this->branch, [
            'category_id' => $this->otherCategory->id,
            'name' => 'Overdue Pump',
            'serial_number' => 'SN-OVERDUE-001',
            'next_calibration_due_date' => now()->subDay()->toDateString(),
            'equipment_operational_status' => 'operational',
        ]);

        $dueSoon = $this->makeEquipment($this->org, $this->branch, [
            'category_id' => $this->otherCategory->id,
            'name' => 'Due Soon Pump',
            'serial_number' => 'SN-DUESOON-001',
            'next_calibration_due_date' => now()->addDays(10)->toDateString(),
            'equipment_operational_status' => 'operational',
        ]);

        $retired = $this->makeEquipment($this->org, $this->branch, [
            'name' => 'Retired X-Ray',
            'serial_number' => 'SN-RETIRED-001',
            'next_calibration_due_date' => now()->subDays(60)->toDateString(),
            'equipment_operational_status' => 'retired',
        ]);

        Sanctum::actingAs($this->ops);

        $all = $this->getJson('/api/v1/equipment')->assertOk();
        $this->assertSame(4, $all->json('meta.total'));

        // Overdue excludes retired equipment.
        $overdueList = $this->getJson('/api/v1/equipment?overdue=1')->assertOk();
        $this->assertSame(1, $overdueList->json('meta.total'));
        $this->assertSame($overdue->id, $overdueList->json('data.0.id'));

        $notOverdue = $this->getJson('/api/v1/equipment?overdue=0')->assertOk();
        $this->assertSame(3, $notOverdue->json('meta.total'));

        // "true"/"false" are accepted as aliases for "1"/"0" on boolean query filters.
        $this->getJson('/api/v1/equipment?overdue=true')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $overdue->id);

        $this->getJson('/api/v1/equipment?overdue=false')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $dueBefore = $this->getJson('/api/v1/equipment?due_before='.now()->addDays(15)->toDateString())->assertOk();
        $this->assertSame(3, $dueBefore->json('meta.total')); // overdue + due soon + retired

        // Date filters compare on the calendar date, even when a full timestamp is supplied.
        $dueBeforeWithTime = $this->getJson('/api/v1/equipment?due_before='.urlencode(now()->addDays(15)->toDateString().' 23:59:59'))->assertOk();
        $this->assertSame(3, $dueBeforeWithTime->json('meta.total'));

        $byCategory = $this->getJson('/api/v1/equipment?category_id='.$this->otherCategory->id)->assertOk();
        $this->assertSame(2, $byCategory->json('meta.total'));

        $byStatus = $this->getJson('/api/v1/equipment?equipment_operational_status=retired')->assertOk();
        $this->assertSame(1, $byStatus->json('meta.total'));
        $this->assertSame($retired->id, $byStatus->json('data.0.id'));

        $bySearch = $this->getJson('/api/v1/equipment?search=DUESOON')->assertOk();
        $this->assertSame(1, $bySearch->json('meta.total'));
        $this->assertSame($dueSoon->id, $bySearch->json('data.0.id'));

        $page1 = $this->getJson('/api/v1/equipment?per_page=2&page=1')->assertOk();
        $this->assertCount(2, $page1->json('data'));
        $this->assertSame(4, $page1->json('meta.total'));
        $this->assertSame(2, $page1->json('meta.per_page'));
        $this->assertSame(2, $page1->json('meta.last_page'));
        $this->assertSame(1, $page1->json('meta.current_page'));

        $page2 = $this->getJson('/api/v1/equipment?per_page=2&page=2')->assertOk();
        $this->assertCount(2, $page2->json('data'));
        $this->assertSame(2, $page2->json('meta.current_page'));

        $this->getJson('/api/v1/equipment?equipment_operational_status=broken')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    public function test_equipment_documents_can_be_uploaded_listed_downloaded_and_deleted(): void
    {
        Sanctum::actingAs($this->ops);

        $upload = $this->post('/api/v1/equipment/'.$this->equipment->id.'/documents', [
            'title' => 'User Manual',
            'document_type' => 'manual',
            'file' => UploadedFile::fake()->create('manual.pdf', 120, 'application/pdf'),
        ], ['Accept' => 'application/json']);

        $upload->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.title', 'User Manual')
            ->assertJsonPath('data.document_type', 'manual')
            ->assertJsonPath('data.original_name', 'manual.pdf')
            ->assertJsonPath('data.mime_type', 'application/pdf')
            ->assertJsonPath('data.uploaded_by.id', $this->ops->id);

        $documentId = $upload->json('data.id');
        $document = \App\Models\EquipmentDocument::findOrFail($documentId);

        $this->assertGreaterThan(0, $document->file_size);
        Storage::disk('equipment_documents')->assertExists($document->file_path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'equipment_document.uploaded', 'auditable_id' => $documentId]);

        $this->getJson('/api/v1/equipment/'.$this->equipment->id.'/documents')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $documentId);

        $this->getJson('/api/v1/equipment/'.$this->equipment->id)
            ->assertOk()
            ->assertJsonPath('data.documents_count', 1)
            ->assertJsonCount(1, 'data.documents');

        // A customer of the owning organization may list and download the document.
        Sanctum::actingAs($this->customer);

        $this->getJson('/api/v1/equipment/'.$this->equipment->id.'/documents')->assertOk()->assertJsonCount(1, 'data');

        $download = $this->get('/api/v1/equipment-documents/'.$documentId.'/download');
        $download->assertOk();
        $this->assertStringContainsString('manual.pdf', (string) $download->headers->get('content-disposition'));
        $this->assertStringStartsWith('application/pdf', (string) $download->headers->get('content-type'));

        // Customers cannot upload or delete.
        $this->post('/api/v1/equipment/'.$this->equipment->id.'/documents', [
            'title' => 'Customer Upload',
            'file' => UploadedFile::fake()->create('manual.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(403);

        $this->deleteJson('/api/v1/equipment-documents/'.$documentId)->assertStatus(403);

        // Operations can delete; the stored file is removed as well.
        Sanctum::actingAs($this->ops);
        $storedPath = $document->file_path;

        $this->deleteJson('/api/v1/equipment-documents/'.$documentId)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('equipment_documents', ['id' => $documentId]);
        Storage::disk('equipment_documents')->assertMissing($storedPath);
        $this->getJson('/api/v1/equipment-documents/'.$documentId.'/download')->assertStatus(404);
    }

    public function test_equipment_document_upload_is_validated(): void
    {
        Sanctum::actingAs($this->ops);
        $url = '/api/v1/equipment/'.$this->equipment->id.'/documents';

        // Disallowed file type.
        $this->post($url, [
            'title' => 'Executable',
            'file' => UploadedFile::fake()->create('setup.exe', 20, 'application/x-msdownload'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['file']]]);

        // Disallowed MIME type disguised with an allowed extension.
        $this->post($url, [
            'title' => 'Text file',
            'file' => UploadedFile::fake()->create('notes.pdf', 5, 'text/plain'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['file']]]);

        // File larger than 5 MB.
        $this->post($url, [
            'title' => 'Too big',
            'file' => UploadedFile::fake()->create('huge.pdf', 6000, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['file']]]);

        // Missing title and invalid document type.
        $this->post($url, [
            'document_type' => 'unknown',
            'file' => UploadedFile::fake()->create('manual.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['title', 'document_type']]]);

        $this->assertDatabaseCount('equipment_documents', 0);
    }

    public function test_only_assigned_engineers_can_upload_documents_for_equipment(): void
    {
        $this->makeInProgressRequest($this->ops, $this->engineer, $this->branch, [$this->equipment]);

        Sanctum::actingAs($this->engineer);
        $this->post('/api/v1/equipment/'.$this->equipment->id.'/documents', [
            'title' => 'Calibration setup sheet',
            'document_type' => 'other',
            'file' => UploadedFile::fake()->create('setup-sheet.pdf', 50, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(201)
            ->assertJsonPath('data.uploaded_by.id', $this->engineer->id);

        // An engineer with no assignment to this equipment is not allowed.
        Sanctum::actingAs($this->otherEngineer);
        $this->post('/api/v1/equipment/'.$this->equipment->id.'/documents', [
            'title' => 'Not my device',
            'file' => UploadedFile::fake()->create('notes.pdf', 50, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(403);
    }

    public function test_calibration_history_aggregates_requests_reports_and_certificates(): void
    {
        $this->equipment->update(['equipment_operational_status' => 'maintenance']);

        $report = $this->certifyEquipment(
            $this->ops,
            $this->engineer,
            $this->makeReviewer(['organization_id' => $this->company->id]),
            $this->makeApprover(['organization_id' => $this->company->id]),
            $this->branch,
            $this->equipment,
            $this->customer
        );

        Sanctum::actingAs($this->customer);

        $history = $this->getJson('/api/v1/equipment/'.$this->equipment->id.'/calibration-history')->assertOk();

        $history->assertJsonPath('data.equipment.id', $this->equipment->id)
            ->assertJsonPath('data.equipment.equipment_operational_status', 'maintenance')
            ->assertJsonPath('data.equipment.last_calibration_date', now()->toDateString())
            ->assertJsonPath('data.equipment.next_calibration_due_date', now()->addYear()->toDateString());

        $this->assertCount(1, $history->json('data.requests'));
        $this->assertSame('CERTIFICATE_ISSUED', $history->json('data.requests.0.status'));

        $this->assertCount(1, $history->json('data.reports'));
        $this->assertSame($report->id, $history->json('data.reports.0.id'));
        $this->assertSame('CERTIFICATE_ISSUED', $history->json('data.reports.0.status'));

        $this->assertCount(1, $history->json('data.certificates'));
        $this->assertSame($report->certificate->certificate_number, $history->json('data.certificates.0.certificate_number'));

        // The assigned engineer can read the same history.
        Sanctum::actingAs($this->engineer);
        $this->getJson('/api/v1/equipment/'.$this->equipment->id.'/calibration-history')
            ->assertOk()
            ->assertJsonCount(1, 'data.reports');
    }
}
