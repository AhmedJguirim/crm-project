<?php

namespace Database\Factories;

use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Models\Organization;
use App\Models\OutboundEmail;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundEmail>
 */
class OutboundEmailFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'sender_id' => null,
            'contact_id' => null,
            'invoice_id' => null,
            'kind' => OutboundEmailKind::Invoice,
            'recipient_email' => fake()->unique()->safeEmail(),
            'status' => OutboundEmailStatus::Queued,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn (): array => [
            'status' => OutboundEmailStatus::Sent,
            'sent_at' => now(),
            'provider_message_id' => '<factory@example.test>',
        ]);
    }
}
