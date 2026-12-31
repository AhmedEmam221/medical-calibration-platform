<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDomainData;
use Tests\TestCase;

class EngineerDirectoryTest extends TestCase
{
    use RefreshDatabase;
    use BuildsDomainData;

    private Organization $company;
    private User $admin;
    private User $ops;
    private User $reviewer;
    private User $approver;
    private User $customer;
    private User $engineerAmr;
    private User $engineerZiad;
    private User $engineerNour;
    private User $engineerOmarA;
    private User $engineerOmarB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->makeCompany(['name' => 'Advanced Medical Calibration Services']);
        $org = $this->makeCustomerOrg(['name' => 'Cairo Medical Center']);
        $branch = $this->makeBranch($org, ['name' => 'Main Hospital']);

        $this->admin = $this->makeAdmin(['organization_id' => $this->company->id, 'name' => 'Omar Hassan']);
        $this->ops = $this->makeOps(['organization_id' => $this->company->id, 'name' => 'Mona Adel']);
        $this->reviewer = $this->makeReviewer(['organization_id' => $this->company->id, 'name' => 'Dr. Salma Nabil']);
        $this->approver = $this->makeApprover(['organization_id' => $this->company->id, 'name' => 'Tarek El-Sayed']);
        $this->customer = $this->makeCustomer($org, $branch, ['name' => 'Dr. Hana Samir']);

        $this->engineerAmr = $this->makeEngineer([
            'organization_id' => $this->company->id,
            'name' => 'Amr Ali',
            'email' => 'amr@calibpro.test',
            'phone' => '+20 10 1111 1111',
        ]);
        $this->engineerZiad = $this->makeEngineer([
            'organization_id' => $this->company->id,
            'name' => 'Ziad Hassan',
            'email' => 'ziad@calibpro.test',
            'phone' => '+20 10 2222 2222',
        ]);
        $this->engineerNour = $this->makeEngineer([
            'organization_id' => $this->company->id,
            'name' => 'Nour Sami',
            'email' => 'nour@calibpro.test',
            'phone' => '+20 10 3333 3333',
            'is_active' => false,
        ]);
        $this->engineerOmarA = $this->makeEngineer([
            'organization_id' => $this->company->id,
            'name' => 'Omar Salem',
            'email' => 'omar.salem1@calibpro.test',
            'phone' => '+20 10 4444 4444',
        ]);
        $this->engineerOmarB = $this->makeEngineer([
            'organization_id' => $this->company->id,
            'name' => 'Omar Salem',
            'email' => 'omar.salem2@calibpro.test',
            'phone' => '+20 10 4444 4445',
        ]);
    }

    public function test_admin_and_customer_service_can_list_all_engineers_only(): void
    {
        foreach ([$this->admin, $this->ops] as $user) {
            Sanctum::actingAs($user);

            $response = $this->getJson('/api/v1/engineers');

            $response->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('message', 'Engineers retrieved.')
                ->assertJsonPath('meta.current_page', 1)
                ->assertJsonPath('meta.per_page', 15)
                ->assertJsonPath('meta.total', 5)
                ->assertJsonPath('meta.last_page', 1)
                ->assertJsonPath('meta.from', 1)
                ->assertJsonPath('meta.to', 5)
                ->assertJsonCount(5, 'data');

            // Ordered by name, then by id for equal names.
            $this->assertSame(
                ['Amr Ali', 'Nour Sami', 'Omar Salem', 'Omar Salem', 'Ziad Hassan'],
                array_column($response->json('data'), 'name')
            );
            $this->assertSame(
                [$this->engineerOmarA->id, $this->engineerOmarB->id],
                [$response->json('data.2.id'), $response->json('data.3.id')]
            );

            // Only field engineers, including inactive ones by default.
            $this->assertSame(
                ['field_engineer'],
                array_values(array_unique(array_column($response->json('data'), 'role')))
            );
            $this->assertSame(
                [
                    $this->engineerAmr->id,
                    $this->engineerNour->id,
                    $this->engineerOmarA->id,
                    $this->engineerOmarB->id,
                    $this->engineerZiad->id,
                ],
                array_column($response->json('data'), 'id')
            );

            $first = $response->json('data.0');
            $this->assertSame('Amr Ali', $first['name']);
            $this->assertSame('amr@calibpro.test', $first['email']);
            $this->assertSame('+20 10 1111 1111', $first['phone']);
            $this->assertSame('Field Engineer', $first['role_label']);
            $this->assertTrue($first['is_active']);
            $this->assertSame($this->company->id, $first['organization_id']);
            $this->assertNull($first['branch_id']);
            $this->assertSame('Advanced Medical Calibration Services', $first['organization']['name']);
            $this->assertArrayNotHasKey('password', $first);
            $this->assertArrayNotHasKey('remember_token', $first);

            $names = array_column($response->json('data'), 'name');
            foreach (['Omar Hassan', 'Mona Adel', 'Dr. Salma Nabil', 'Tarek El-Sayed', 'Dr. Hana Samir'] as $nonEngineer) {
                $this->assertNotContains($nonEngineer, $names);
            }
        }
    }

    public function test_only_admin_and_customer_service_can_list_engineers(): void
    {
        $forbidden = [
            $this->engineerAmr,
            $this->reviewer,
            $this->approver,
            $this->customer,
        ];

        foreach ($forbidden as $user) {
            Sanctum::actingAs($user);

            $this->getJson('/api/v1/engineers')
                ->assertStatus(403)
                ->assertJsonPath('success', false)
                ->assertJsonPath('error.code', 'FORBIDDEN')
                ->assertJsonMissingPath('data');
        }
    }

    public function test_guests_and_inactive_users_cannot_list_engineers(): void
    {
        $this->getJson('/api/v1/engineers')
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $this->admin->update(['is_active' => false]);
        Sanctum::actingAs($this->admin->fresh());

        $this->getJson('/api/v1/engineers')
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'ACCOUNT_DISABLED');
    }

    public function test_engineers_can_be_filtered_by_active_status_and_search(): void
    {
        Sanctum::actingAs($this->admin);

        foreach (['true', '1'] as $value) {
            $active = $this->getJson('/api/v1/engineers?is_active='.$value);
            $active->assertOk()
                ->assertJsonPath('meta.total', 4)
                ->assertJsonCount(4, 'data');
            $this->assertSame([true], array_values(array_unique(array_column($active->json('data'), 'is_active'))));
            $this->assertNotContains($this->engineerNour->id, array_column($active->json('data'), 'id'));
        }

        foreach (['false', '0'] as $value) {
            $inactive = $this->getJson('/api/v1/engineers?is_active='.$value);
            $inactive->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $this->engineerNour->id)
                ->assertJsonPath('data.0.is_active', false);
        }

        // Search matches name, email, or phone (case-insensitive ASCII).
        $this->getJson('/api/v1/engineers?search=amr')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->engineerAmr->id);

        $this->getJson('/api/v1/engineers?search=ZIAD@CALIBPRO')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->engineerZiad->id);

        $this->getJson('/api/v1/engineers?search=3333')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->engineerNour->id);

        // Filters combine with AND.
        $combined = $this->getJson('/api/v1/engineers?is_active=true&search=Salem');
        $combined->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonCount(2, 'data');
        $this->assertSame(
            [$this->engineerOmarA->id, $this->engineerOmarB->id],
            array_column($combined->json('data'), 'id')
        );

        $this->getJson('/api/v1/engineers?is_active=true&search=Sami')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null);

        // An empty search is ignored.
        $this->getJson('/api/v1/engineers?search=')
            ->assertOk()
            ->assertJsonPath('meta.total', 5);
    }

    public function test_engineer_filters_are_validated(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/engineers?is_active=maybe')
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['is_active']]]);

        $this->getJson('/api/v1/engineers?search='.str_repeat('a', 101))
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['search']]]);
    }

    public function test_engineer_list_is_paginated(): void
    {
        User::query()->whereIn('id', [
            $this->engineerAmr->id,
            $this->engineerZiad->id,
            $this->engineerNour->id,
            $this->engineerOmarA->id,
            $this->engineerOmarB->id,
        ])->delete();

        for ($i = 1; $i <= 18; $i++) {
            $this->makeEngineer([
                'organization_id' => $this->company->id,
                'name' => sprintf('Engineer %02d', $i),
                'email' => sprintf('engineer%02d@calibpro.test', $i),
            ]);
        }

        Sanctum::actingAs($this->admin);

        $first = $this->getJson('/api/v1/engineers');
        $first->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.total', 18)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 15)
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('data.0.name', 'Engineer 01')
            ->assertJsonPath('data.14.name', 'Engineer 15');

        $second = $this->getJson('/api/v1/engineers?page=2');
        $second->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.from', 16)
            ->assertJsonPath('meta.to', 18)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.name', 'Engineer 16')
            ->assertJsonPath('data.2.name', 'Engineer 18');

        $this->getJson('/api/v1/engineers?per_page=5')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 5)
            ->assertJsonPath('meta.last_page', 4)
            ->assertJsonCount(5, 'data');

        // per_page is clamped to 100; invalid values fall back to the default of 15.
        $this->getJson('/api/v1/engineers?per_page=500')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100)
            ->assertJsonCount(18, 'data');

        foreach (['0', '-3', 'abc'] as $invalid) {
            $this->getJson('/api/v1/engineers?per_page='.$invalid)
                ->assertOk()
                ->assertJsonPath('meta.per_page', 15);
        }
    }
}
