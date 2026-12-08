<?php

namespace Database\Factories;

use App\Models\Quote;
use App\Models\QuoteLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds a consistent line (its total follows the same rounding as the invoice lines), but never touches
 * `quotes.amount`.
 *
 * @extends Factory<QuoteLine>
 */
class QuoteLineFactory extends Factory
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
            'quote_id' => Quote::factory(),
            'organization_id' => fn (array $attributes): ?int => Quote::query()->withoutGlobalScope('organization')->whereKey($attributes['quote_id'])->value('organization_id'),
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
