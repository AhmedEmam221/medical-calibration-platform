<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Branch>
 */
class BranchFactory extends Factory
{
    protected $model = Branch::class;

    /**
     * @return array<string, mixed>
     */
    public function definition()
    {
        $city = $this->faker->randomElement(['Cairo', 'Alexandria', 'Giza', 'Mansoura', 'Luxor']);

        return [
            'organization_id' => Organization::factory()->customer(),
            'name' => $this->faker->city().' Branch',
            'code' => 'BR-'.$this->faker->unique()->numerify('####'),
            'address' => $this->faker->streetAddress(),
            'city' => $city,
            'phone' => '+20 2 '.$this->faker->numerify('### ####'),
            'contact_person' => $this->faker->name(),
            'is_active' => true,
        ];
    }

    public function inactive(): self
    {
        return $this->state(['is_active' => false]);
    }
}
