<?php

namespace Database\Factories;

use App\Support\Roles;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    public const DEFAULT_PASSWORD = 'Password123!';

    /**
     * @return array<string, mixed>
     */
    public function definition()
    {
        return [
            'name' => $this->faker->name(),
            'email' => $this->faker->unique()->safeEmail(),
            'email_verified_at' => now(),
            // The User model hashes plain-text passwords in setPasswordAttribute().
            'password' => self::DEFAULT_PASSWORD,
            'role' => Roles::CUSTOMER,
            'phone' => '+20 10 '.$this->faker->numerify('### ####'),
            'job_title' => $this->faker->jobTitle(),
            'is_active' => true,
            'remember_token' => Str::random(10),
        ];
    }

    public function admin(): self
    {
        return $this->state(['role' => Roles::ADMIN, 'job_title' => 'Platform Administrator']);
    }

    public function customerService(): self
    {
        return $this->state(['role' => Roles::CUSTOMER_SERVICE, 'job_title' => 'Customer Service Coordinator']);
    }

    public function engineer(): self
    {
        return $this->state(['role' => Roles::FIELD_ENGINEER, 'job_title' => 'Field Service Engineer']);
    }

    public function technicalReviewer(): self
    {
        return $this->state(['role' => Roles::TECHNICAL_REVIEWER, 'job_title' => 'Technical Reviewer']);
    }

    public function finalApprover(): self
    {
        return $this->state(['role' => Roles::FINAL_APPROVER, 'job_title' => 'Final Approver']);
    }

    public function customer(): self
    {
        return $this->state(['role' => Roles::CUSTOMER, 'job_title' => 'Biomedical Engineer']);
    }

    public function inactive(): self
    {
        return $this->state(['is_active' => false]);
    }

    public function forOrganization($organization, $branch = null): self
    {
        return $this->state([
            'organization_id' => is_object($organization) ? $organization->id : $organization,
            'branch_id' => is_object($branch) ? $branch->id : $branch,
        ]);
    }

    public function unverified(): self
    {
        return $this->state(['email_verified_at' => null]);
    }
}
