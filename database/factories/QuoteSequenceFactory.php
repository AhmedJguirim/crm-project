<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\QuoteSequence;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QuoteSequence>
 */
class QuoteSequenceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'year' => 2026,
            'last_sequence' => 1,
        ];
    }
}
