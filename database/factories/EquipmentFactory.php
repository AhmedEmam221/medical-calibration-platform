<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Support\EquipmentStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Equipment>
 */
class EquipmentFactory extends Factory
{
    protected $model = Equipment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition()
    {
        return [
            'organization_id' => Organization::factory()->customer(),
            'branch_id' => function (array $attributes) {
                return Branch::factory()->create(['organization_id' => $attributes['organization_id']])->id;
            },
            'category_id' => EquipmentCategory::factory(),
            'name' => Str::title($this->faker->words(2, true)),
            'manufacturer' => $this->faker->randomElement(['Philips', 'GE Healthcare', 'Siemens Healthineers', 'Dräger', 'Roche', 'Sysmex']),
            'model' => strtoupper($this->faker->bothify('??-###')),
            'serial_number' => strtoupper($this->faker->unique()->bothify('SN-####-????')),
            'asset_tag' => strtoupper($this->faker->bothify('AST-#####')),
            'calibration_interval_months' => 12,
            'last_calibration_date' => null,
            'next_calibration_due_date' => null,
            'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
            'notes' => null,
        ];
    }

    public function status(string $status): self
    {
        return $this->state(['equipment_operational_status' => $status]);
    }

    public function retired(): self
    {
        return $this->status(EquipmentStatus::RETIRED);
    }

    public function forBranch($branch): self
    {
        return $this->state([
            'organization_id' => is_object($branch) ? $branch->organization_id : Branch::findOrFail($branch)->organization_id,
            'branch_id' => is_object($branch) ? $branch->id : $branch,
        ]);
    }

    public function dueOn(string $date): self
    {
        return $this->state(['next_calibration_due_date' => $date]);
    }
}
