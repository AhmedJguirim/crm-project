<?php

namespace Database\Factories;

use App\Models\Contact;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'do_not_email' => false,
            'status' => null,
            'phone' => fake()->optional(0.6)->phoneNumber(),
            'lead_source' => null,
            'custom_field_values' => [],
        ];
    }

    public function withoutEmail(): static
    {
        return $this->state(fn (array $attributes) => [
            'email' => null,
        ]);
    }

    public function doNotEmail(): static
    {
        return $this->state(fn (array $attributes) => [
            'do_not_email' => true,
        ]);
    }

    public function withTags(array $tagIds): static
    {
        return $this->afterCreating(function ($contact) use ($tagIds) {
            $contact->tags()->sync($tagIds);
        });
    }

    public function withCustomFields(array $values): static
    {
        return $this->state(fn (array $attributes) => [
            'custom_field_values' => $values,
        ]);
    }

    public function mergedInto(Contact $survivor): static
    {
        return $this->state(fn (array $attributes) => [
            'organization_id' => $survivor->organization_id,
            'merged_into_id' => $survivor->id,
            'merged_at' => now(),
            'deleted_at' => now(),
        ]);
    }

    public function erased(): static
    {
        return $this->state(fn (array $attributes) => [
            'name' => 'Erased contact',
            'email' => null,
            'phone' => null,
            'erased_at' => now(),
            'deleted_at' => now(),
        ]);
    }
}
