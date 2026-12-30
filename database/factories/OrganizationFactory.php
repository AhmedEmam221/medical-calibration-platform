<?php

namespace Database\Factories;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Organization>
 */
class OrganizationFactory extends Factory
{
    protected $model = Organization::class;

    /**
     * @return array<string, mixed>
     */
    public function definition()
    {
        $city = $this->faker->randomElement(['Cairo', 'Alexandria', 'Giza', 'Mansoura', 'Luxor']);

        return [
            'name' => $this->faker->unique()->company(),
            'type' => Organization::TYPE_CUSTOMER,
            'code' => strtoupper(Str::random(3)).'-'.$this->faker->unique()->numerify('####'),
            'email' => $this->faker->unique()->companyEmail(),
            'phone' => '+20 2 '.$this->faker->numerify('### ####'),
            'address' => $this->faker->streetAddress(),
            'city' => $city,
            'country' => 'Egypt',
            'contact_person' => $this->faker->name(),
            'is_active' => true,
        ];
    }

    public function calibrationCompany(): self
    {
        return $this->state([
            'type' => Organization::TYPE_CALIBRATION_COMPANY,
        ]);
    }

    public function customer(): self
    {
        return $this->state([
            'type' => Organization::TYPE_CUSTOMER,
        ]);
    }

    public function inactive(): self
    {
        return $this->state(['is_active' => false]);
    }
}
