<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundEmailCc>
 */
class OutboundEmailCcFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'outbound_email_id' => OutboundEmail::factory(),
            'contact_id' => null,
            'recipient_email' => fake()->unique()->safeEmail(),
            'dropped_reason' => null,
        ];
    }
}
