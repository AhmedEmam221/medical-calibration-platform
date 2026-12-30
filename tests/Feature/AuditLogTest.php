<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CalibrationReport;
use App\Models\CalibrationRequest;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDomainData;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;
    use BuildsDomainData;

    private Organization $company;
    private Organization $org;
    private Branch $branch;
    private User $admin;
    private User $ops;
    private User $engineer;
    private User $reviewer;
    private User $approver;
    private User $customer;

    private AuditLog $log1;
    private AuditLog $log2;
    private AuditLog $log3;
    private AuditLog $log4;
    private AuditLog $log5;
    private AuditLog $log6;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->makeCompany();
        $this->org = $this->makeCustomerOrg(['name' => 'Cairo Medical Center']);
        $this->branch = $this->makeBranch($this->org);

        $this->admin = $this->makeAdmin(['organization_id' => $this->company->id]);
        $this->ops = $this->makeOps(['organization_id' => $this->company->id]);
        $this->engineer = $this->makeEngineer(['organization_id' => $this->company->id]);
        $this->reviewer = $this->makeReviewer(['organization_id' => $this->company->id]);
        $this->approver = $this->makeApprover(['organization_id' => $this->company->id]);
        $this->customer = $this->makeCustomer($this->org, $this->branch);

        $this->log1 = $this->makeLog(
            $this->admin,
            'report.submitted',
            CalibrationReport::class,
            101,
            'Report R-101 submitted for review.',
            '2026-06-01 09:00:00',
            null,
            ['status' => 'SUBMITTED']
        );

        $this->log2 = $this->makeLog(
            $this->reviewer,
            'report.technically_approved',
            CalibrationReport::class,
            101,
            'Report R-101 technically approved.',
            '2026-06-02 10:00:00',
            ['status' => 'UNDER_TECHNICAL_REVIEW'],
            ['status' => 'TECHNICALLY_APPROVED']
        );

        $this->log3 = $this->makeLog(
            $this->customer,
            'calibration_request.created',
            CalibrationRequest::class,
            201,
            'Calibration request CR-2026-00001 created.',
            '2026-06-03 11:00:00',
            null,
            ['status' => 'NEW']
        );

        $this->log4 = $this->makeLog(
            $this->reviewer,
            'report.returned',
            CalibrationReport::class,
            102,
            'Report R-102 returned for correction.',
            '2026-06-04 12:00:00',
            ['status' => 'UNDER_TECHNICAL_REVIEW'],
            ['status' => 'RETURNED_FOR_CORRECTION']
        );

        $this->log5 = $this->makeLog(
            $this->admin,
            'equipment.updated',
            Equipment::class,
            301,
            'Equipment status changed to maintenance.',
            '2026-06-05 13:00:00',
            ['equipment_operational_status' => 'operational'],
            ['equipment_operational_status' => 'maintenance']
        );

        $this->log6 = $this->makeLog(
            $this->admin,
            'report.submitted',
            CalibrationReport::class,
            102,
            'Report R-102 submitted for review.',
            '2026-06-06 14:00:00',
            null,
            ['status' => 'SUBMITTED']
        );
    }

    private function makeLog(
        User $user,
        string $action,
        ?string $auditableType,
        ?int $auditableId,
        string $description,
        string $createdAt,
        ?array $oldValues = null,
        ?array $newValues = null
    ): AuditLog {
        return AuditLog::create([
            'user_id' => $user->id,
            'action' => $action,
            'auditable_type' => $auditableType,
            'auditable_id' => $auditableId,
            'description' => $description,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit test agent',
            'created_at' => Carbon::parse($createdAt),
        ]);
    }

    private function auditLogs(array $filters = []): TestResponse
    {
        $url = '/api/v1/audit-logs'.(empty($filters) ? '' : '?'.http_build_query($filters));

        return $this->getJson($url);
    }

    /**
     * @param  array<int, AuditLog>  $logs  Expected logs in newest-first order.
     */
    private function assertLogIds(TestResponse $response, array $logs): void
    {
        $response->assertOk();
        $this->assertSame(
            array_map(fn (AuditLog $log) => $log->id, $logs),
            array_column($response->json('data'), 'id')
        );
    }

    public function test_audit_logs_index_is_admin_only_and_returns_newest_first(): void
    {
        // Guests get a 401 before the role middleware runs.
        $this->auditLogs()
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        foreach ([$this->ops, $this->engineer, $this->reviewer, $this->approver, $this->customer] as $user) {
            Sanctum::actingAs($user);

            $this->auditLogs()
                ->assertStatus(403)
                ->assertJsonPath('success', false)
                ->assertJsonPath('error.code', 'FORBIDDEN')
                ->assertJsonPath('error.details.required_roles', ['admin'])
                ->assertJsonPath('error.details.your_role', $user->role);
        }

        Sanctum::actingAs($this->admin);

        $response = $this->auditLogs();

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Audit logs retrieved.')
            ->assertJsonCount(6, 'data')
            ->assertJsonPath('meta.total', 6)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 6);

        $this->assertLogIds($response, [$this->log6, $this->log5, $this->log4, $this->log3, $this->log2, $this->log1]);

        // Full resource shape; auditable_type is rendered as the short model name.
        $response->assertJsonPath('data.0.id', $this->log6->id)
            ->assertJsonPath('data.0.action', 'report.submitted')
            ->assertJsonPath('data.0.description', 'Report R-102 submitted for review.')
            ->assertJsonPath('data.0.user.id', $this->admin->id)
            ->assertJsonPath('data.0.user.name', $this->admin->name)
            ->assertJsonPath('data.0.user.email', $this->admin->email)
            ->assertJsonPath('data.0.user.role', 'admin')
            ->assertJsonPath('data.0.auditable_type', 'CalibrationReport')
            ->assertJsonPath('data.0.auditable_id', 102)
            ->assertJsonPath('data.0.old_values', null)
            ->assertJsonPath('data.0.new_values', ['status' => 'SUBMITTED'])
            ->assertJsonPath('data.0.ip_address', '127.0.0.1')
            ->assertJsonPath('data.0.user_agent', 'PHPUnit test agent')
            ->assertJsonPath('data.0.created_at', '2026-06-06T14:00:00.000000Z');

        $response->assertJsonPath('data.1.id', $this->log5->id)
            ->assertJsonPath('data.1.auditable_type', 'Equipment')
            ->assertJsonPath('data.1.auditable_id', 301)
            ->assertJsonPath('data.1.old_values', ['equipment_operational_status' => 'operational'])
            ->assertJsonPath('data.1.new_values', ['equipment_operational_status' => 'maintenance']);

        $response->assertJsonPath('data.2.id', $this->log4->id)
            ->assertJsonPath('data.2.auditable_type', 'CalibrationReport')
            ->assertJsonPath('data.2.user.id', $this->reviewer->id)
            ->assertJsonPath('data.2.user.role', 'technical_reviewer')
            ->assertJsonPath('data.2.old_values', ['status' => 'UNDER_TECHNICAL_REVIEW'])
            ->assertJsonPath('data.2.new_values', ['status' => 'RETURNED_FOR_CORRECTION'])
            ->assertJsonPath('data.2.created_at', '2026-06-04T12:00:00.000000Z');

        $response->assertJsonPath('data.3.id', $this->log3->id)
            ->assertJsonPath('data.3.auditable_type', 'CalibrationRequest')
            ->assertJsonPath('data.3.auditable_id', 201)
            ->assertJsonPath('data.3.user.role', 'customer');
    }

    public function test_action_filter_matches_exactly_and_supports_trailing_wildcard_prefixes(): void
    {
        Sanctum::actingAs($this->admin);

        $exact = $this->auditLogs(['action' => 'report.submitted']);
        $this->assertLogIds($exact, [$this->log6, $this->log1]);
        $exact->assertJsonPath('meta.total', 2);

        $this->assertLogIds($this->auditLogs(['action' => 'report.technically_approved']), [$this->log2]);
        $this->assertLogIds($this->auditLogs(['action' => 'equipment.updated']), [$this->log5]);

        // Without a trailing "*" the value is an exact match, never a prefix match.
        $this->auditLogs(['action' => 'report'])
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        $this->auditLogs(['action' => 'report.sub'])
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        // Trailing "*" turns the value into a prefix match.
        $this->assertLogIds($this->auditLogs(['action' => 'report.*']), [$this->log6, $this->log4, $this->log2, $this->log1]);
        $this->auditLogs(['action' => 'report.*'])->assertJsonPath('meta.total', 4);

        $this->assertLogIds($this->auditLogs(['action' => 'report.sub*']), [$this->log6, $this->log1]);

        $this->assertLogIds($this->auditLogs(['action' => 'calibration_request.*']), [$this->log3]);
        $this->assertLogIds($this->auditLogs(['action' => 'equipment.*']), [$this->log5]);

        // A wildcard that matches nothing returns an empty page, not an error.
        $this->auditLogs(['action' => 'report.cancelled'])
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null);

        $this->auditLogs(['action' => '*'])
            ->assertOk()
            ->assertJsonCount(6, 'data')
            ->assertJsonPath('meta.total', 6);
    }

    public function test_auditable_type_accepts_short_names_and_fully_qualified_class_names(): void
    {
        Sanctum::actingAs($this->admin);

        // Short model name.
        $short = $this->auditLogs(['auditable_type' => 'CalibrationReport']);
        $this->assertLogIds($short, [$this->log6, $this->log4, $this->log2, $this->log1]);
        $short->assertJsonPath('meta.total', 4);
        foreach ($short->json('data') as $row) {
            $this->assertSame('CalibrationReport', $row['auditable_type']);
            $this->assertContains($row['auditable_id'], [101, 102]);
        }

        // Fully-qualified class name.
        $fqcn = $this->auditLogs(['auditable_type' => CalibrationReport::class]);
        $this->assertLogIds($fqcn, [$this->log6, $this->log4, $this->log2, $this->log1]);
        $fqcn->assertJsonPath('meta.total', 4);

        $this->assertLogIds($this->auditLogs(['auditable_type' => 'Equipment']), [$this->log5]);
        $this->assertLogIds($this->auditLogs(['auditable_type' => Equipment::class]), [$this->log5]);
        $this->assertLogIds($this->auditLogs(['auditable_type' => 'CalibrationRequest']), [$this->log3]);

        // Unknown model names simply match nothing.
        $this->auditLogs(['auditable_type' => 'UnknownModel'])
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        // auditable_id combined with auditable_type narrows to one entity.
        $report101 = $this->auditLogs(['auditable_type' => 'CalibrationReport', 'auditable_id' => 101]);
        $this->assertLogIds($report101, [$this->log2, $this->log1]);
        $report101->assertJsonPath('meta.total', 2);

        $report102 = $this->auditLogs(['auditable_type' => 'CalibrationReport', 'auditable_id' => 102]);
        $this->assertLogIds($report102, [$this->log6, $this->log4]);

        // auditable_id on its own works across types.
        $this->assertLogIds($this->auditLogs(['auditable_id' => 102]), [$this->log6, $this->log4]);
        $this->auditLogs(['auditable_id' => 999])->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_user_auditable_and_action_filters_can_be_combined(): void
    {
        Sanctum::actingAs($this->admin);

        $byReviewer = $this->auditLogs(['user_id' => $this->reviewer->id]);
        $this->assertLogIds($byReviewer, [$this->log4, $this->log2]);
        $byReviewer->assertJsonPath('meta.total', 2);
        foreach ($byReviewer->json('data') as $row) {
            $this->assertSame($this->reviewer->id, $row['user']['id']);
        }

        $byAdmin = $this->auditLogs(['user_id' => $this->admin->id]);
        $this->assertLogIds($byAdmin, [$this->log6, $this->log5, $this->log1]);
        $byAdmin->assertJsonPath('meta.total', 3);

        $this->assertLogIds($this->auditLogs(['user_id' => $this->customer->id]), [$this->log3]);

        // admin + report.submitted -> both of the admin's submission events for reports 102 and 101.
        $this->assertLogIds(
            $this->auditLogs(['user_id' => $this->admin->id, 'action' => 'report.submitted']),
            [$this->log6, $this->log1]
        );

        // reviewer + report.* -> the reviewer's two report events (the customer request event is excluded).
        $this->assertLogIds(
            $this->auditLogs(['user_id' => $this->reviewer->id, 'action' => 'report.*']),
            [$this->log4, $this->log2]
        );

        // Fully combined filter.
        $combined = $this->auditLogs([
            'action' => 'report.submitted',
            'auditable_type' => 'CalibrationReport',
            'auditable_id' => 101,
            'user_id' => $this->admin->id,
            'search' => 'R-101',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-01',
        ]);
        $this->assertLogIds($combined, [$this->log1]);
        $combined->assertJsonPath('meta.total', 1);

        // A user with no audit events.
        $otherAdmin = $this->makeAdmin(['organization_id' => $this->company->id]);
        $this->auditLogs(['user_id' => $otherAdmin->id])
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);
    }

    public function test_date_range_and_search_filters(): void
    {
        Sanctum::actingAs($this->admin);

        // date_from is inclusive.
        $from = $this->auditLogs(['date_from' => '2026-06-02']);
        $this->assertLogIds($from, [$this->log6, $this->log5, $this->log4, $this->log3, $this->log2]);
        $from->assertJsonPath('meta.total', 5);

        // date_to is inclusive.
        $to = $this->auditLogs(['date_to' => '2026-06-03']);
        $this->assertLogIds($to, [$this->log3, $this->log2, $this->log1]);
        $to->assertJsonPath('meta.total', 3);

        // Both bounds: 2026-06-02 .. 2026-06-04.
        $range = $this->auditLogs(['date_from' => '2026-06-02', 'date_to' => '2026-06-04']);
        $this->assertLogIds($range, [$this->log4, $this->log3, $this->log2]);
        $range->assertJsonPath('meta.total', 3);

        // Same start and end date matches everything recorded on that day only.
        $singleDay = $this->auditLogs(['date_from' => '2026-06-01', 'date_to' => '2026-06-01']);
        $this->assertLogIds($singleDay, [$this->log1]);
        $singleDay->assertJsonPath('meta.total', 1);

        // Dates compare on the calendar date, regardless of the time of day.
        $this->assertLogIds(
            $this->auditLogs(['date_from' => '2026-06-06 00:00:00', 'date_to' => '2026-06-06 23:59:59']),
            [$this->log6]
        );

        // A range with no events.
        $this->auditLogs(['date_from' => '2026-06-07'])
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        // A range that ends before it starts.
        $this->auditLogs(['date_from' => '2026-06-05', 'date_to' => '2026-06-01'])
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        // Search matches a substring of the description.
        $this->assertLogIds($this->auditLogs(['search' => 'returned']), [$this->log4]);
        $this->assertLogIds($this->auditLogs(['search' => 'R-102']), [$this->log6, $this->log4]);
        $this->assertLogIds($this->auditLogs(['search' => 'CR-2026-00001']), [$this->log3]);
        $this->assertLogIds($this->auditLogs(['search' => 'maintenance']), [$this->log5]);

        $this->auditLogs(['search' => 'no-such-text'])
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        // Search combined with a date range.
        $this->assertLogIds(
            $this->auditLogs(['search' => 'R-102', 'date_from' => '2026-06-04', 'date_to' => '2026-06-06']),
            [$this->log6, $this->log4]
        );
        $this->assertLogIds(
            $this->auditLogs(['search' => 'R-102', 'date_from' => '2026-06-05']),
            [$this->log6]
        );
    }

    public function test_audit_logs_pagination_and_filter_validation(): void
    {
        Sanctum::actingAs($this->admin);

        $page1 = $this->auditLogs(['per_page' => 2]);
        $page1->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 6)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 2);
        $this->assertLogIds($page1, [$this->log6, $this->log5]);

        $page3 = $this->auditLogs(['per_page' => 2, 'page' => 3]);
        $page3->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.current_page', 3)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.from', 5)
            ->assertJsonPath('meta.to', 6);
        $this->assertLogIds($page3, [$this->log2, $this->log1]);

        // A page beyond the last one is an empty page, not an error.
        $this->auditLogs(['per_page' => 2, 'page' => 4])
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 6)
            ->assertJsonPath('meta.current_page', 4)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null);

        // Pagination applies to filtered results.
        $filtered = $this->auditLogs(['action' => 'report.*', 'per_page' => 2, 'page' => 2]);
        $filtered->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.from', 3)
            ->assertJsonPath('meta.to', 4);
        $this->assertLogIds($filtered, [$this->log2, $this->log1]);

        // per_page is clamped to 100; non-positive or non-numeric values fall back to 20.
        $this->auditLogs(['per_page' => 500])->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->auditLogs(['per_page' => 0])->assertOk()->assertJsonPath('meta.per_page', 20);
        $this->auditLogs(['per_page' => -5])->assertOk()->assertJsonPath('meta.per_page', 20);
        $this->auditLogs(['per_page' => 'abc'])->assertOk()->assertJsonPath('meta.per_page', 20);

        // Invalid filters return the standard 422 validation envelope with per-field details.
        $this->auditLogs(['date_from' => 'not-a-date'])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['code', 'details' => ['date_from']]]);

        $this->auditLogs(['date_to' => '2026-13-40'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['date_to']]]);

        $this->auditLogs(['user_id' => 'abc'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['user_id']]]);

        $this->auditLogs(['auditable_id' => 'abc'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['auditable_id']]]);

        $this->auditLogs(['action' => str_repeat('a', 81)])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['action']]]);

        $this->auditLogs(['search' => str_repeat('a', 101)])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['search']]]);

        // Several invalid filters are reported together.
        $multi = $this->auditLogs(['user_id' => 'abc', 'date_from' => 'nope', 'search' => str_repeat('x', 101)]);
        $multi->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['user_id', 'date_from', 'search']]]);

        // Boundary values at the maximum length are accepted (and simply match nothing).
        $this->auditLogs(['action' => str_repeat('a', 80)])
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->auditLogs(['search' => str_repeat('a', 100)])
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        // Nullable filters may be sent empty.
        $this->auditLogs(['action' => '', 'search' => '', 'auditable_type' => ''])
            ->assertOk()
            ->assertJsonPath('meta.total', 6);
    }
}
