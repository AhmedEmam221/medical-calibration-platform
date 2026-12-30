<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsDomainData;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;
    use BuildsDomainData;

    public function test_login_returns_a_bearer_token_and_the_user_profile(): void
    {
        $org = $this->makeCustomerOrg(['name' => 'Cairo Medical Center']);
        $branch = $this->makeBranch($org, ['name' => 'Main Hospital']);
        $user = $this->makeCustomer($org, $branch, ['email' => 'customer@example.test', 'name' => 'Dr. Hana Samir']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'customer@example.test',
            'password' => 'Password123!',
            'device_name' => 'phpunit',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.email', 'customer@example.test')
            ->assertJsonPath('data.user.role', 'customer')
            ->assertJsonPath('data.user.organization.name', 'Cairo Medical Center')
            ->assertJsonPath('data.user.branch.name', 'Main Hospital')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => ['id', 'name', 'email', 'role', 'role_label', 'is_active', 'organization_id', 'branch_id', 'organization', 'branch', 'organization_ids'],
                    'token',
                    'token_type',
                ],
            ]);

        $this->assertNotEmpty($response->json('data.token'));
        $this->assertArrayNotHasKey('password', $response->json('data.user'));
        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'phpunit', 'tokenable_id' => $user->id]);
        $this->assertTrue(Hash::check('Password123!', $user->fresh()->password));
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'user_id' => $user->id]);
    }

    public function test_login_rejects_invalid_credentials_without_revealing_which_field_was_wrong(): void
    {
        $this->makeOps(['email' => 'ops@example.test']);

        $this->postJson('/api/v1/auth/login', ['email' => 'ops@example.test', 'password' => 'wrong-password'])
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');

        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'Password123!'])
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_inactive_account_cannot_login_even_with_the_correct_password(): void
    {
        $this->makeOps(['email' => 'disabled@example.test'])->update(['is_active' => false]);

        $this->postJson('/api/v1/auth/login', ['email' => 'disabled@example.test', 'password' => 'Password123!'])
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'ACCOUNT_DISABLED');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_validates_its_payload(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['success', 'message', 'error' => ['code', 'details' => ['email', 'password']]]);
    }

    public function test_me_and_logout_work_with_a_real_bearer_token(): void
    {
        $this->makeOps(['email' => 'ops@example.test', 'name' => 'Mona Adel']);

        $login = $this->postJson('/api/v1/auth/login', ['email' => 'ops@example.test', 'password' => 'Password123!']);
        $token = $login->json('data.token');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'ops@example.test')
            ->assertJsonPath('data.role', 'customer_service');

        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        // Simulate a fresh HTTP request lifecycle (in tests the auth guard instance survives between calls).
        $this->app['auth']->forgetGuards();

        // The revoked token can no longer be used.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_token_of_a_deactivated_user_is_rejected(): void
    {
        $user = $this->makeEngineer(['email' => 'engineer@example.test']);
        $token = $user->createToken('test')->plainTextToken;
        $user->update(['is_active' => false]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'ACCOUNT_DISABLED');
    }

    public function test_protected_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $this->getJson('/api/v1/calibration-requests')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $this->getJson('/api/v1/does-not-exist')
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_api_root_returns_a_discovery_document(): void
    {
        $this->getJson('/')
            ->assertOk()
            ->assertJsonPath('version', 'v1')
            ->assertJsonPath('base_url', url('/api/v1'));
    }
}
