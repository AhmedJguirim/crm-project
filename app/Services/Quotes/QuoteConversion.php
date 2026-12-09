<?php

namespace App\Services\Quotes;

use App\Enums\DealStatus;
use App\Enums\InvoiceStatus;
use App\Enums\QuoteStatus;
use App\Exceptions\InvoiceLinesRefused;
use App\Exceptions\QuoteConversionRefused;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Services\Deals\DealStageMover;
use App\Services\Deals\DefaultPipeline;
use App\Services\Invoices\InvoiceLines;
use App\Services\Invoices\InvoiceNumbers;
use App\Support\LocalTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The only code that converts a quote to an invoice and marks it converted.
 */
class QuoteConversion
{
    /**
     * Creates a Draft invoice from the quote and marks the quote converted, in one transaction. The quote row is locked
     * and checked again on the locked row: a quote converted, moved or deleted since `$quote` was read is refused and
     * nothing is written. With `$markDealWon`, the deal of the quote is moved to Won (an already Won deal is left
     * alone).
     *
     * @return array{invoice: Invoice, dealWon: bool}
     *
     * @throws QuoteConversionRefused
     */
    public function convert(Quote $quote, bool $markDealWon): array
    {
        try {
            return DB::transaction(function () use ($quote, $markDealWon): array {
                $locked = Quote::query()->with('lines')->whereKey($quote->getKey())->lockForUpdate()->first();

                $this->refuseUnlessConvertible($locked);

                $invoice = InvoiceNumbers::withNextNumber(
                    $locked->organization,
                    fn (string $number): Invoice => $this->createInvoice($locked, $number),
                );

                $locked->forceFill(['converted_invoice_id' => $invoice->getKey(), 'converted_at' => now()])->save();

                $dealWon = $markDealWon && $this->winDeal($locked);

                $quote->setRawAttributes($locked->getAttributes(), true);

                return ['invoice' => $invoice, 'dealWon' => $dealWon];
            });
        } catch (InvoiceLinesRefused $exception) {
            throw new QuoteConversionRefused($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @phpstan-assert Quote $locked
     *
     * @throws QuoteConversionRefused
     */
    private function refuseUnlessConvertible(?Quote $locked): void
    {
        if ($locked === null) {
            throw new QuoteConversionRefused('This quote was deleted. Reload the page.');
        }

        if ($locked->isConverted()) {
            throw new QuoteConversionRefused('This quote was already converted to an invoice.');
        }

        if ($locked->status !== QuoteStatus::Accepted) {
            throw new QuoteConversionRefused('Only an accepted quote can be converted. Reload the page and try again.');
        }

        if ($locked->contact_id !== null && $locked->contact?->trashed()) {
            throw new QuoteConversionRefused('The contact of this quote was deleted. Pick another contact on the quote, then convert it.');
        }

        if ($locked->company_id !== null && $locked->company?->trashed()) {
            throw new QuoteConversionRefused('The company of this quote was deleted. Move the quote back to Draft, pick another company, then convert it.');
        }
    }

    /**
     * Writes the Draft invoice with the bill-to, currency, VAT settings and lines of the quote. The lines are
     * recomputed by the same line math, so the amount and the tax total equal the quote's.
     */
    private function createInvoice(Quote $quote, string $number): Invoice
    {
        $today = LocalTime::todayDate(Organization::validTimezoneOrUtc($quote->organization->timezone));

        $invoice = Invoice::create([
            'organization_id' => $quote->organization_id,
            'contact_id' => $quote->contact_id,
            'company_id' => $quote->company_id,
            'deal_id' => $quote->deal_id,
            'currency' => $quote->currency,
            'default_tax_rate' => $quote->default_tax_rate,
            'tax_exempt_note' => $quote->tax_exempt_note,
            'notes' => $quote->notes,
            'invoice_number' => $number,
            'amount' => '0.00',
            'status' => InvoiceStatus::Draft,
            'created_by' => Auth::id(),
            'issued_at' => $today,
            'payment_terms' => 30,
            'due_at' => CarbonImmutable::parse($today)->addDays(30)->toDateString(),
        ]);

        $lines = $quote->lines->map(fn (QuoteLine $line): array => [
            'description' => $line->description,
            'quantity' => (string) $line->quantity,
            'unit_price' => (string) $line->unit_price,
            'tax_rate' => (string) $line->tax_rate,
        ])->values()->all();

        app(InvoiceLines::class)->replace($invoice, $lines);

        return $invoice;
    }

    /**
     * Moves the deal of the quote to Won like the "Move to Won" action of the deal page (a model save, so the stage
     * history and the segments follow). Returns whether the deal was moved.
     */
    private function winDeal(Quote $quote): bool
    {
        if ($quote->deal_id === null) {
            return false;
        }

        $deal = Deal::query()->whereKey($quote->deal_id)->lockForUpdate()->first();

        if ($deal === null || $deal->status === DealStatus::Won) {
            return false;
        }

        DealStageMover::move($deal, DefaultPipeline::stageOfType($deal->organization_id, DealStatus::Won));

        return true;
    }
}
