<?php

namespace App\Services\Invoices;

use App\Enums\InvoiceStatus;
use App\Exceptions\InvoiceLinesRefused;
use App\Models\Invoice;
use App\Support\MoneyLimit;
use Illuminate\Support\Facades\DB;

/**
 * The only code that writes invoice lines and the total derived from them: the lines of a Draft invoice are replaced as
 * a whole and `invoices.amount` is stored as the sum of the line totals in the same transaction. Money is handled as
 * integer cents (never floats) with one rounding rule: a line total is quantity x unit price rounded half up to the
 * cent.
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
     * @param  list<array{description: mixed, quantity: mixed, unit_price: mixed}>  $lines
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

            foreach ($rows as $index => $row) {
                $locked->lines()->create([
                    'organization_id' => $locked->organization_id,
                    'position' => $index + 1,
                    'description' => $row['description'],
                    'quantity' => self::decimal($row['quantity']),
                    'unit_price' => self::decimal($row['unit_price']),
                    'line_total' => self::decimal($row['total']),
                ]);

                $total += $row['total'];
            }

            $locked->amount = self::decimal($total);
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
     * @return list<array{description: string, quantity: int, unit_price: int, total: int}>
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
            $sum += $row['total'];
            $rows[] = $row;
        }

        if ($sum > self::MAX_CENTS) {
            throw new InvoiceLinesRefused("The invoice total can't be more than {$max}.");
        }

        return $rows;
    }

    /**
     * @return array{description: string, quantity: int, unit_price: int, total: int}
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

        return [
            'description' => $description,
            'quantity' => $quantity,
            'unit_price' => $price,
            'total' => $total,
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
     * The sum of the line totals of the lines that have one, in cents. Display only.
     *
     * @param  array<mixed>  $lines
     */
    public static function previewTotalCents(array $lines): int
    {
        $total = 0;

        foreach ($lines as $line) {
            if (is_array($line)) {
                $total += self::previewLineCents($line['quantity'] ?? null, $line['unit_price'] ?? null) ?? 0;
            }
        }

        return $total;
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

    private static function decimal(int $hundredths): string
    {
        return number_format($hundredths / 100, 2, '.', '');
    }
}
