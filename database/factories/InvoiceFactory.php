<?php

namespace Database\Factories;

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    public function definition(): array
    {
        $status = fake()->randomElement(InvoiceStatus::cases());
        $paidAt = $status === InvoiceStatus::Paid
            ? fake()->dateTimeBetween('-30 days', 'now')
            : null;

        $amount = fake()->randomFloat(2, 100, 25000);
        $amountPaid = match ($status) {
            InvoiceStatus::Paid => $amount,
            InvoiceStatus::Partial => fake()->randomFloat(2, 10, $amount - 10),
            default => 0,
        };
        $paymentTerms = fake()->randomElement([7, 14, 15, 30, 45, 60, 90, 0]);

        return [
            'organization_id' => Organization::factory(),
            'contact_id' => Contact::factory(),
            'deal_id' => null,
            'invoice_number' => sprintf('INV-%s-%d', now()->year, fake()->unique()->numberBetween(5000, 9999)),
            'amount' => $amount,
            'amount_paid' => $amountPaid,
            'payment_terms' => $paymentTerms,
            'status' => $status,
            'issued_at' => fake()->dateTimeBetween('-45 days', 'now'),
            'due_at' => fake()->dateTimeBetween('-10 days', '+30 days'),
            'paid_at' => $paidAt,
            'notes' => fake()->optional(0.7)->sentence(),
        ];
    }

    /**
     * An invoice billed to the company, without a contact person unless asked for one (created in the company's organization).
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

    /**
     * An invoice in the given currency, with the exchange rate (home units per 1 invoice unit) when it has one.
     */
    public function inCurrency(Currency $currency, ?string $exchangeRate = null): static
    {
        return $this->state(fn (): array => [
            'currency' => $currency,
            'exchange_rate' => $exchangeRate,
        ]);
    }
}
