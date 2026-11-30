<?php

namespace App\Services\Invoices;

use App\Enums\InvoiceStatus;
use App\Exceptions\InvoiceLinesRefused;
use App\Models\Invoice;
use App\Support\MoneyLimit;
use Illuminate\Support\Facades\DB;

/**
 * The only code that writes invoice lines and the total derived from them: the lines of a Draft invoice are replaced as
 * a whole and `invoices.amount` is stored as the sum of the line totals plus the sum of the line taxes (`tax_total`) in
 * the same transaction. Money is handled as integer cents (never floats) with one rounding rule: a line total is
 * quantity x unit price rounded half up to the cent, and the tax of a line is its total x tax rate rounded half up to
 * the cent, line by line, then summed.
 */
class InvoiceLines
{
    public const MAX_LINES = 100;

    private const MAX_CENTS = 9_999_999_999;

    /**
     * Replaces every line of the invoice and stores the amount. The invoice row is locked and the rules are checked
     * again on the locked row, so an invoice issued while the change waits is refused. Nothing is written when a rule
     * is broken.
     *
     * @param  list<array{description: mixed, quantity: mixed, unit_price: mixed, tax_rate?: mixed}>  $lines
     *
     * @throws InvoiceLinesRefused
     */
    public function replace(Invoice $invoice, array $lines): void
    {
        DB::transaction(function () use ($invoice, $lines): void {
            $locked = Invoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            $this->refuseWhenLocked($locked);

            $rows = $this->computeRows($locked, $lines);

            $locked->lines()->delete();

            $total = 0;
            $tax = 0;

            foreach ($rows as $index => $row) {
                $locked->lines()->create([
                    'organization_id' => $locked->organization_id,
                    'position' => $index + 1,
                    'description' => $row['description'],
                    'quantity' => self::decimal($row['quantity']),
                    'unit_price' => self::decimal($row['unit_price']),
                    'line_total' => self::decimal($row['total']),
                    'tax_rate' => self::decimal($row['rate']),
                    'line_tax' => self::decimal($row['tax']),
                ]);

                $total += $row['total'] + $row['tax'];
                $tax += $row['tax'];
            }

            $locked->amount = self::decimal($total);
            $locked->tax_total = self::decimal($tax);
            $locked->save();

            $invoice->setRawAttributes($locked->getAttributes(), true);
            $invoice->unsetRelation('lines');
        });
    }

    /**
     * Stores the one line `Invoice::displayLines()` shows for an invoice that has none (description = deal title or
     * "Invoice N", quantity 1, unit price = amount), whatever the status and the payments. The invoice row is locked
     * and checked again for lines, so a second or a concurrent call stores nothing. The invoice itself is never saved:
     * its amount stays as it is. Returns whether a line was stored.
     *
     * @throws InvoiceLinesRefused when the amount is below 0
     */
    public function storeSingleLine(Invoice $invoice): bool
    {
        return DB::transaction(function () use ($invoice): bool {
            $locked = Invoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->lines()->exists()) {
                return false;
            }

            $amount = (string) $locked->amount;

            if (str_starts_with($amount, '-')) {
                throw new InvoiceLinesRefused('The amount is below 0.');
            }

            $locked->lines()->create([
                'organization_id' => $locked->organization_id,
                'position' => 1,
                'description' => $locked->deal?->title ?? "Invoice {$locked->invoice_number}",
                'quantity' => '1.00',
                'unit_price' => $amount,
                'line_total' => $amount,
            ]);

            $invoice->unsetRelation('lines');

            return true;
        });
    }

    /**
     * @throws InvoiceLinesRefused
     */
    private function refuseWhenLocked(Invoice $invoice): void
    {
        if ($invoice->status !== InvoiceStatus::Draft) {
            throw new InvoiceLinesRefused("The lines can't change once the invoice is issued.");
        }

        if ((float) $invoice->amount_paid > 0 || $invoice->payments()->exists()) {
            throw new InvoiceLinesRefused("The lines can't change once a payment is recorded.");
        }
    }

    /**
     * @param  array<mixed>  $lines
     * @return list<array{description: string, quantity: int, unit_price: int, total: int, rate: int, tax: int}>
     *
     * @throws InvoiceLinesRefused
     */
    private function computeRows(Invoice $invoice, array $lines): array
    {
        if ($lines === []) {
            throw new InvoiceLinesRefused('An invoice needs at least one line.');
        }

        if (count($lines) > self::MAX_LINES) {
            throw new InvoiceLinesRefused('An invoice can have at most '.self::MAX_LINES.' lines.');
        }

        $max = $invoice->formatMoney(MoneyLimit::MAX);
        $rows = [];
        $sum = 0;
        $number = 0;

        foreach (array_values($lines) as $line) {
            $number++;

            $row = $this->computeRow($line, $number, $max);
            $sum += $row['total'] + $row['tax'];
            $rows[] = $row;
        }

        if ($sum > self::MAX_CENTS) {
            throw new InvoiceLinesRefused("The invoice total can't be more than {$max}.");
        }

        return $rows;
    }

    /**
     * @return array{description: string, quantity: int, unit_price: int, total: int, rate: int, tax: int}
     *
     * @throws InvoiceLinesRefused
     */
    private function computeRow(mixed $line, int $number, string $max): array
    {
        if (! is_array($line)
            || ! array_key_exists('description', $line)
            || ! array_key_exists('quantity', $line)
            || ! array_key_exists('unit_price', $line)) {
            throw new InvoiceLinesRefused("Line {$number} needs a description, a quantity and a unit price.");
        }

        $description = is_string($line['description']) && mb_check_encoding($line['description'], 'UTF-8')
            ? (string) preg_replace('/^[\s\p{Z}\p{Cc}]+|[\s\p{Z}\p{Cc}]+$/u', '', str_replace("\0", '', $line['description']))
            : '';

        if ($description === '') {
            throw new InvoiceLinesRefused("Line {$number} needs a description.");
        }

        if (mb_strlen($description) > 255) {
            throw new InvoiceLinesRefused("The description of line {$number} can't be longer than 255 characters.");
        }

        $quantity = self::hundredths($line['quantity']);

        if ($quantity === null || $quantity === 0) {
            throw new InvoiceLinesRefused("The quantity of line {$number} must be a number above 0 with at most 2 decimals.");
        }

        $price = self::hundredths($line['unit_price']);

        if ($price === null) {
            throw new InvoiceLinesRefused("The unit price of line {$number} must be a number of 0 or more with at most 2 decimals.");
        }

        $total = self::previewLineCents($line['quantity'], $line['unit_price']);

        if ($total === null) {
            throw new InvoiceLinesRefused("The total of line {$number} can't be more than {$max}.");
        }

        $rate = self::rateHundredths($line['tax_rate'] ?? null);

        if ($rate === null) {
            throw new InvoiceLinesRefused("The tax rate of line {$number} must be a number from 0 to 100 with at most 2 decimals.");
        }

        return [
            'description' => $description,
            'quantity' => $quantity,
            'unit_price' => $price,
            'total' => $total,
            'rate' => $rate,
            'tax' => intdiv($total * $rate + 5000, 10000),
        ];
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
            $tax += intdiv($net * $rate + 5000, 10000);
        }

        return ['subtotal' => $subtotal, 'tax' => $tax, 'total' => $subtotal + $tax];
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

    private static function decimal(int $hundredths): string
    {
        return number_format($hundredths / 100, 2, '.', '');
    }
}
