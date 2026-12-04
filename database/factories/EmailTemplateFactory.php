<?php

namespace Database\Factories;

use App\Models\EmailTemplate;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailTemplate>
 */
class EmailTemplateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->unique()->words(3, true),
            'subject' => 'Following up on our call',
            'body' => '<p>Hello {{contact.first_name}},</p><p>Thanks for your time today.</p><p>{{user.name}}</p>',
        ];
    }
}
