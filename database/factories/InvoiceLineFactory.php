<?php

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds a consistent line (its total follows the same rounding as the service), but never touches `invoices.amount`:
 * use `App\Services\Invoices\InvoiceLines::replace()` when the invoice total matters.
 *
 * @extends Factory<InvoiceLine>
 */
class InvoiceLineFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $quantity = fake()->numberBetween(1, 10).'.00';
        $unitPrice = number_format(fake()->randomFloat(2, 10, 500), 2, '.', '');

        return [
            'invoice_id' => Invoice::factory(),
            'organization_id' => fn (array $attributes): ?int => Invoice::query()->withoutGlobalScope('organization')->whereKey($attributes['invoice_id'])->value('organization_id'),
            'position' => 1,
            'description' => fake()->sentence(3),
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'line_total' => fn (array $attributes): string => self::lineTotal((string) $attributes['quantity'], (string) $attributes['unit_price']),
        ];
    }

    /**
     * The line total of a quantity and a unit price, rounded half up to the cent.
     */
    private static function lineTotal(string $quantity, string $unitPrice): string
    {
        $quantityHundredths = (int) round((float) $quantity * 100);
        $priceCents = (int) round((float) $unitPrice * 100);

        return number_format(intdiv($quantityHundredths * $priceCents + 50, 100) / 100, 2, '.', '');
    }
}
