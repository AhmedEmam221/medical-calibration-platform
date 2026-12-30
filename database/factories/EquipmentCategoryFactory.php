<?php

namespace Database\Factories;

use App\Models\EquipmentCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\EquipmentCategory>
 */
class EquipmentCategoryFactory extends Factory
{
    protected $model = EquipmentCategory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition()
    {
        $name = Str::title($this->faker->unique()->words(2, true));

        return [
            'name' => $name,
            'description' => $this->faker->sentence(10),
        ];
    }
}
