<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->company(),
            'notes' => fake()->optional(0.5)->sentence(),
            'custom_field_values' => [],
        ];
    }

    public function mergedInto(Company $survivor): static
    {
        return $this->state(fn (array $attributes) => [
            'organization_id' => $survivor->organization_id,
            'merged_into_id' => $survivor->id,
            'merged_at' => now(),
            'deleted_at' => now(),
        ]);
    }
}
