<?php

namespace Database\Factories;

use App\Enums\Currency;
use App\Enums\QuoteStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Quote;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Quote>
 */
class QuoteFactory extends Factory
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
            'contact_id' => fn (array $attributes) => Contact::factory()->state(['organization_id' => $attributes['organization_id']]),
            'company_id' => null,
            'deal_id' => null,
            'quote_number' => sprintf('Q-%s-%d', now()->year, fake()->unique()->numberBetween(5000, 9999)),
            'status' => QuoteStatus::Draft,
            'currency' => Currency::Usd,
            'amount' => fake()->randomFloat(2, 100, 25000),
            'tax_total' => 0,
            'issued_at' => today(),
            'valid_until' => today()->addDays(30),
            'notes' => null,
            'created_by' => null,
        ];
    }

    /**
     * A quote billed to the company, without a contact person unless asked for one (created in the company's organization).
     */
    public function billedToCompany(Company $company, bool $withContact = false): static
    {
        return $this->state(fn (): array => [
            'organization_id' => $company->organization_id,
            'company_id' => $company->id,
            'contact_id' => $withContact
                ? Contact::factory()->state(['organization_id' => $company->organization_id])
                : null,
        ]);
    }
}
