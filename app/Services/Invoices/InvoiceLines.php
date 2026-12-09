<?php

namespace App\Services\Invoices;

use App\Enums\InvoiceStatus;
use App\Exceptions\InvoiceLinesRefused;
use App\Exceptions\LinesRefused;
use App\Models\Invoice;
use App\Support\LineMath;
use App\Support\MoneyLimit;
use Illuminate\Support\Facades\DB;

/**
 * The only code that writes invoice lines and the total derived from them: the lines of a Draft invoice are replaced as
 * a whole and `invoices.amount` is stored as the sum of the line totals plus the sum of the line taxes (`tax_total`) in
 * the same transaction. The rules and the rounding of the lines are in `App\Support\LineMath`.
 */
class InvoiceLines
{
    public const MAX_LINES = LineMath::MAX_LINES;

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
                    'quantity' => LineMath::decimal($row['quantity']),
                    'unit_price' => LineMath::decimal($row['unit_price']),
                    'line_total' => LineMath::decimal($row['total']),
                    'tax_rate' => LineMath::decimal($row['rate']),
                    'line_tax' => LineMath::decimal($row['tax']),
                ]);

                $total += $row['total'] + $row['tax'];
                $tax += $row['tax'];
            }

            $locked->amount = LineMath::decimal($total);
            $locked->tax_total = LineMath::decimal($tax);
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
        try {
            return LineMath::computeRows($lines, 'invoice', $invoice->formatMoney(MoneyLimit::MAX));
        } catch (LinesRefused $exception) {
            throw new InvoiceLinesRefused($exception->getMessage(), 0, $exception);
        }
    }
}
