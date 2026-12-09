<?php

use App\Enums\InvoiceStatus;
use App\Exceptions\InvoiceLinesRefused;
use App\Exceptions\LinesRefused;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use App\Support\LineMath;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow('2026-02-21 12:00:00');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'invoice_number' => 'INV-2026-0001',
        'amount' => '100.00',
        'amount_paid' => 0,
        'status' => InvoiceStatus::Draft,
        'due_at' => '2026-02-26',
        'paid_at' => null,
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('stored invoice values match the golden values and LineMath', function (array $lines, string $amount, string $taxTotal, array $lineTotals, array $lineTaxes) {
    app(InvoiceLines::class)->replace($this->invoice, $lines);

    $this->invoice->refresh();
    $stored = $this->invoice->lines()->orderBy('position')->get();
    $preview = LineMath::previewTotals($lines);

    expect($this->invoice->amount)->toBe($amount)
        ->and($this->invoice->tax_total)->toBe($taxTotal)
        ->and($stored->pluck('line_total')->all())->toBe($lineTotals)
        ->and($stored->pluck('line_tax')->all())->toBe($lineTaxes)
        ->and($this->invoice->amount)->toBe(LineMath::decimal($preview['total']))
        ->and($this->invoice->tax_total)->toBe(LineMath::decimal($preview['tax']));
})->with([
    '3 x 33.33 @ 19' => [[invoiceLineState('Item', '3', '33.33', '19')], '118.99', '19.00', ['99.99'], ['19.00']],
    'half-cent up' => [[invoiceLineState('Item', '0.5', '0.05', '20')], '0.04', '0.01', ['0.03'], ['0.01']],
    'tax 0.4 cent' => [[invoiceLineState('Item', '1', '0.04', '10')], '0.04', '0.00', ['0.04'], ['0.00']],
    'tax 0.5 cent' => [[invoiceLineState('Item', '1', '0.05', '10')], '0.06', '0.01', ['0.05'], ['0.01']],
    'three lines' => [
        [invoiceLineState('Item', '2.5', '19.99', '7.5'), invoiceLineState('Item', '1', '100.00', '0'), invoiceLineState('Item', '1.25', '8.10')],
        '163.86', '3.75', ['49.98', '100.00', '10.13'], ['3.75', '0.00', '0.00'],
    ],
]);

test('a forged line on an invoice is still an InvoiceLinesRefused and nothing is written', function () {
    $lines = [['description' => 'Work', 'quantity' => '1', 'unit_price' => '-5.00']];
    $message = 'The unit price of line 1 must be a number of 0 or more with at most 2 decimals.';

    expect(fn () => app(InvoiceLines::class)->replace($this->invoice, $lines))->toThrow(InvoiceLinesRefused::class, $message);

    $caught = null;

    try {
        app(InvoiceLines::class)->replace($this->invoice, $lines);
    } catch (InvoiceLinesRefused $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(LinesRefused::class)
        ->and($caught::class)->toBe(InvoiceLinesRefused::class)
        ->and($caught->getMessage())->toBe($message)
        ->and($caught->getPrevious())->toBeInstanceOf(LinesRefused::class)
        ->and($this->invoice->fresh()->amount)->toBe('100.00')
        ->and($this->invoice->lines()->count())->toBe(0);
});

test('the invoice messages keep the invoice wording and its formatted limit', function () {
    expect(fn () => app(InvoiceLines::class)->replace($this->invoice, []))->toThrow(InvoiceLinesRefused::class, 'An invoice needs at least one line.');

    expect(fn () => app(InvoiceLines::class)->replace($this->invoice, [
        invoiceLineState('Item', '1', '60000000.00'),
        invoiceLineState('Item', '1', '60000000.00'),
    ]))->toThrow(InvoiceLinesRefused::class, "The invoice total can't be more than ".$this->invoice->formatMoney(99999999.99).'.');
});
