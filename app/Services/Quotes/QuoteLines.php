<?php

namespace App\Services\Quotes;

use App\Enums\QuoteStatus;
use App\Exceptions\LinesRefused;
use App\Models\Quote;
use App\Support\LineMath;
use App\Support\MoneyLimit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;

/**
 * The only code that writes quote lines and the totals derived from them.
 */
class QuoteLines
{
    public const MAX_LINES = LineMath::MAX_LINES;

    /**
     * Replaces every line of the quote and stores the amount and the tax total. The quote row is locked and its status
     * is checked again on the locked row, so a quote sent while the change waits is refused. Nothing is written when a
     * rule is broken.
     *
     * @param  list<array{description: mixed, quantity: mixed, unit_price: mixed, tax_rate?: mixed}>  $lines
     *
     * @throws LinesRefused
     */
    public function replace(Quote $quote, array $lines): void
    {
        DB::transaction(function () use ($quote, $lines): void {
            $locked = Quote::query()->whereKey($quote->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== QuoteStatus::Draft) {
                throw new LinesRefused("The lines can't change once the quote is sent.");
            }

            $rows = LineMath::computeRows(
                $lines,
                'quote',
                (string) Number::currency(MoneyLimit::MAX, $locked->currency->value, precision: 2),
            );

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

            $quote->setRawAttributes($locked->getAttributes(), true);
            $quote->unsetRelation('lines');
        });
    }
}
