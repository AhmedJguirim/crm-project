<?php

namespace App\Support;

use App\Exceptions\LinesRefused;
use App\Models\InvoiceLine;
use App\Models\QuoteLine;

/**
 * The rules and the rounding of the lines of a money document (invoice, quote). Pure: no database, no money
 * formatting. Money is handled as integer cents (never floats) with one rounding rule: a line total is quantity x unit
 * price rounded half up to the cent, and the tax of a line is its total x tax rate rounded half up to the cent, line
 * by line, then summed.
 */
final class LineMath
{
    public const MAX_LINES = 100;

    public const MAX_CENTS = 9_999_999_999;

    /**
     * One row per tax rate above 0, from the stored line taxes, lowest rate first; empty when no line is taxed.
     *
     * @param  iterable<InvoiceLine|QuoteLine>  $lines
     * @return list<array{rate: string, tax: string}>
     */
    public static function taxBreakdown(iterable $lines): array
    {
        $groups = [];

        foreach ($lines as $line) {
            if ((float) $line->tax_rate <= 0) {
                continue;
            }

            $key = number_format((float) $line->tax_rate, 2, '.', '');

            $groups[$key] ??= ['line' => $line, 'cents' => 0];
            $groups[$key]['cents'] += (int) round((float) $line->line_tax * 100);
        }

        uksort($groups, fn (string $a, string $b): int => (float) $a <=> (float) $b);

        return array_values(array_map(fn (array $group): array => [
            'rate' => $group['line']->displayTaxRate(),
            'tax' => number_format($group['cents'] / 100, 2, '.', ''),
        ], $groups));
    }

    /**
     * Checks the lines and computes every row in integer cents. `$maxLabel` is the limit already formatted in the
     * currency of the document.
     *
     * @param  array<mixed>  $lines
     * @param  'invoice'|'quote'  $document
     * @return list<array{description: string, quantity: int, unit_price: int, total: int, rate: int, tax: int}>
     *
     * @throws LinesRefused
     */
    public static function computeRows(array $lines, string $document, string $maxLabel): array
    {
        $article = match ($document) {
            'invoice' => 'An invoice',
            'quote' => 'A quote',
        };

        if ($lines === []) {
            throw new LinesRefused("{$article} needs at least one line.");
        }

        if (count($lines) > self::MAX_LINES) {
            throw new LinesRefused("{$article} can have at most ".self::MAX_LINES.' lines.');
        }

        $rows = [];
        $sum = 0;
        $number = 0;

        foreach (array_values($lines) as $line) {
            $number++;

            $row = self::computeRow($line, $number, $maxLabel);
            $sum += $row['total'] + $row['tax'];
            $rows[] = $row;
        }

        if ($sum > self::MAX_CENTS) {
            throw new LinesRefused("The {$document} total can't be more than {$maxLabel}.");
        }

        return $rows;
    }

    /**
     * The total of one line in cents (quantity x unit price rounded half up), or null when either value is not a
     * decimal string with at most 2 decimals, the quantity is 0 or the total would pass the limit. Display only: it
     * never writes and never decides what is stored.
     */
    public static function previewLineCents(mixed $quantity, mixed $unitPrice): ?int
    {
        $quantity = self::hundredths($quantity);
        $price = self::hundredths($unitPrice);

        if ($quantity === null || $quantity === 0 || $price === null) {
            return null;
        }

        if ($price > 0 && $quantity > intdiv(self::MAX_CENTS * 100 + 49, $price)) {
            return null;
        }

        return intdiv($quantity * $price + 50, 100);
    }

    /**
     * The subtotal, the tax and the total (gross) of the lines of the form in cents, with the same per-line half-up rule
     * as the stored values: a line without a valid total counts 0, an invalid tax rate counts as 0, a line that is not
     * an array is skipped. Display only: never writes, never decides what is stored.
     *
     * @param  array<mixed>  $lines
     * @return array{subtotal: int, tax: int, total: int}
     */
    public static function previewTotals(array $lines): array
    {
        $subtotal = 0;
        $tax = 0;

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $net = self::previewLineCents($line['quantity'] ?? null, $line['unit_price'] ?? null) ?? 0;
            $rate = self::rateHundredths($line['tax_rate'] ?? null) ?? 0;

            $subtotal += $net;
            $tax += self::lineTaxCents($net, $rate);
        }

        return ['subtotal' => $subtotal, 'tax' => $tax, 'total' => $subtotal + $tax];
    }

    public static function decimal(int $hundredths): string
    {
        return number_format($hundredths / 100, 2, '.', '');
    }

    /**
     * @return array{description: string, quantity: int, unit_price: int, total: int, rate: int, tax: int}
     *
     * @throws LinesRefused
     */
    private static function computeRow(mixed $line, int $number, string $maxLabel): array
    {
        if (! is_array($line)
            || ! array_key_exists('description', $line)
            || ! array_key_exists('quantity', $line)
            || ! array_key_exists('unit_price', $line)) {
            throw new LinesRefused("Line {$number} needs a description, a quantity and a unit price.");
        }

        $description = is_string($line['description']) && mb_check_encoding($line['description'], 'UTF-8')
            ? (string) preg_replace('/^[\s\p{Z}\p{Cc}]+|[\s\p{Z}\p{Cc}]+$/u', '', str_replace("\0", '', $line['description']))
            : '';

        if ($description === '') {
            throw new LinesRefused("Line {$number} needs a description.");
        }

        if (mb_strlen($description) > 255) {
            throw new LinesRefused("The description of line {$number} can't be longer than 255 characters.");
        }

        $quantity = self::hundredths($line['quantity']);

        if ($quantity === null || $quantity === 0) {
            throw new LinesRefused("The quantity of line {$number} must be a number above 0 with at most 2 decimals.");
        }

        $price = self::hundredths($line['unit_price']);

        if ($price === null) {
            throw new LinesRefused("The unit price of line {$number} must be a number of 0 or more with at most 2 decimals.");
        }

        $total = self::previewLineCents($line['quantity'], $line['unit_price']);

        if ($total === null) {
            throw new LinesRefused("The total of line {$number} can't be more than {$maxLabel}.");
        }

        $rate = self::rateHundredths($line['tax_rate'] ?? null);

        if ($rate === null) {
            throw new LinesRefused("The tax rate of line {$number} must be a number from 0 to 100 with at most 2 decimals.");
        }

        return [
            'description' => $description,
            'quantity' => $quantity,
            'unit_price' => $price,
            'total' => $total,
            'rate' => $rate,
            'tax' => self::lineTaxCents($total, $rate),
        ];
    }

    /**
     * A decimal string with at most 8 integer digits and 2 decimals as integer hundredths, or null for anything else
     * (floats and integers included).
     */
    private static function hundredths(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^\d{1,8}(?:\.\d{1,2})?\z/', $value) !== 1) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', $value), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    /**
     * A tax rate as integer hundredths of a percent: absent or null is 0, otherwise a decimal string with at most 3
     * integer digits and 2 decimals that is not above 100.00; null for anything else.
     */
    private static function rateHundredths(mixed $value): ?int
    {
        if ($value === null) {
            return 0;
        }

        if (! is_string($value) || preg_match('/^\d{1,3}(?:\.\d{1,2})?\z/', $value) !== 1) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', $value), 2, '');
        $hundredths = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        return $hundredths <= 10000 ? $hundredths : null;
    }

    /**
     * The tax of a line in cents: its net total x the rate (in hundredths of a percent) rounded half up.
     */
    private static function lineTaxCents(int $netCents, int $rateHundredths): int
    {
        return intdiv($netCents * $rateHundredths + 5000, 10000);
    }
}
