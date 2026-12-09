<?php

namespace App\Services\Quotes;

use App\Enums\QuoteStatus;
use App\Exceptions\QuoteStatusRefused;
use App\Models\Quote;
use Illuminate\Support\Facades\DB;

/**
 * The only code that changes the status of a quote after it was created.
 */
class QuoteStatuses
{
    /**
     * Moves the quote to the status. The row is locked and checked again on the locked row: a quote converted, or moved
     * by someone else since `$quote` was read, is refused and nothing is written.
     *
     * @throws QuoteStatusRefused
     */
    public function change(Quote $quote, QuoteStatus $to): void
    {
        DB::transaction(function () use ($quote, $to): void {
            $locked = Quote::query()->whereKey($quote->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isConverted()) {
                throw new QuoteStatusRefused("This quote was converted to an invoice, so its status can't change.");
            }

            if ($locked->status !== $quote->status || ! $locked->status->canMoveTo($to)) {
                throw new QuoteStatusRefused('This quote was changed by someone else. Reload the page and try again.');
            }

            $locked->status = $to;
            $locked->save();

            $quote->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
