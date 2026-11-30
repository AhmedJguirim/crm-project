<?php

use App\Enums\Currency;
use App\Enums\InvoicePaymentKind;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\PaymentMethod;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\User;
use App\Services\Invoices\InvoiceLedger;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;

/*
 * FEAT-163: one PDF row per invoice line, and the synthetic line for an invoice without stored lines.
 */

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin']);

    $this->makeInvoice = fn (array $attributes = []): Invoice => Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'invoice_number' => 'INV-2026-001',
        'amount' => '0.00',
        'amount_paid' => 0,
        'status' => InvoiceStatus::Draft,
        'due_at' => '2026-12-01',
        'paid_at' => null,
        ...$attributes,
    ]);

    $this->invoice = ($this->makeInvoice)();
    app(InvoiceLines::class)->replace($this->invoice, [
        ['description' => 'Discovery workshop', 'quantity' => '1.5', 'unit_price' => '33.33'],
        ['description' => 'Hosting', 'quantity' => '3', 'unit_price' => '1200'],
        ['description' => 'Rounding check', 'quantity' => '0.33', 'unit_price' => '0.15'],
    ]);
    $this->invoice = $this->invoice->fresh();
});

function linesPdfHtml(Invoice $invoice): string
{
    $invoice = Invoice::query()->findOrFail($invoice->id);

    return view('pdf.invoice', [
        'invoice' => $invoice->load(['contact', 'deal.pipelineStage', 'organization', 'lines']),
        'organization' => $invoice->organization,
        'logoDataUri' => null,
    ])->render();
}

/**
 * @return array<int, array<int, string>>
 */
function linesPdfBodyRows(string $html): array
{
    preg_match('#<tbody>(.*?)</tbody>#s', $html, $body);
    preg_match_all('#<tr>(.*?)</tr>#s', $body[1] ?? '', $rows);

    return array_map(function (string $row): array {
        preg_match_all('#<td[^>]*>(.*?)</td>#s', $row, $cells);

        return array_map(fn (string $cell): string => trim(html_entity_decode(strip_tags($cell))), $cells[1]);
    }, $rows[1]);
}

/**
 * @return array<int, string>
 */
function linesPdfHeaders(string $html): array
{
    preg_match('#<thead>(.*?)</thead>#s', $html, $head);
    preg_match_all('#<th[^>]*>(.*?)</th>#s', $head[1] ?? '', $cells);

    return array_map('trim', $cells[1]);
}

function linesPdfFooterCell(string $html, string $label): ?string
{
    preg_match('#<tfoot>(.*?)</tfoot>#s', $html, $foot);
    if (! preg_match('#<td[^>]*>\s*'.preg_quote($label, '#').'\s*</td>\s*<td[^>]*>(.*?)</td>#s', $foot[1] ?? '', $match)) {
        return null;
    }

    return trim($match[1]);
}

test('one row per line, in position order', function () {
    $html = linesPdfHtml($this->invoice);

    expect(linesPdfBodyRows($html))->toBe([
        ['Discovery workshop', '1.5', '$33.33', '$50.00'],
        ['Hosting', '3', '$1,200.00', '$3,600.00'],
        ['Rounding check', '0.33', '$0.15', '$0.05'],
    ])
        ->and(linesPdfHeaders($html))->toBe(['Description', 'Qty', 'Unit Price', 'Amount'])
        ->and(linesPdfFooterCell($html, 'Subtotal'))->toBe('$3,650.05')
        ->and(linesPdfFooterCell($html, 'Balance Due'))->toBe('$3,650.05')
        ->and($html)->not->toContain('Amount Paid')
        ->and($html)->toContain('<td colspan="3">Subtotal</td>');

    $this->get(route('invoices.pdf', $this->invoice))->assertOk()->assertHeader('content-type', 'application/pdf');
});

test('the lines print in position order whatever the insert order', function () {
    $lines = $this->invoice->lines()->get();
    InvoiceLine::query()->whereKey($lines[0]->id)->update(['position' => 9]);
    InvoiceLine::query()->whereKey($lines[2]->id)->update(['position' => 5]);
    InvoiceLine::query()->whereKey($lines[1]->id)->update(['position' => 7]);

    expect(array_column(linesPdfBodyRows(linesPdfHtml($this->invoice)), 0))
        ->toBe(['Rounding check', 'Hosting', 'Discovery workshop']);
});

test('paid and balance after a payment', function () {
    $this->invoice->forceFill(['status' => InvoiceStatus::Sent])->save();
    app(InvoiceLedger::class)->record($this->invoice, InvoicePaymentKind::Payment, '650.05', '2026-11-20', PaymentMethod::BankTransfer, null, $this->olga);

    $html = linesPdfHtml($this->invoice);

    expect(linesPdfFooterCell($html, 'Subtotal'))->toBe('$3,650.05')
        ->and(linesPdfFooterCell($html, 'Amount Paid'))->toBe('- $650.05')
        ->and(linesPdfFooterCell($html, 'Balance Due'))->toBe('$3,000.00')
        ->and($html)->toContain('<td colspan="3" style="border-top: none; color: #15803d;">Amount Paid</td>');
});

test('an invoice without stored lines prints the synthetic line and saves nothing', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-002', 'amount' => '1200.00', 'status' => InvoiceStatus::Sent]);
    $before = InvoiceLine::query()->count();

    $html = linesPdfHtml($invoice);

    expect(linesPdfBodyRows($html))->toBe([['Invoice INV-2026-002', '1', '$1,200.00', '$1,200.00']])
        ->and(linesPdfFooterCell($html, 'Subtotal'))->toBe('$1,200.00')
        ->and(InvoiceLine::query()->count())->toBe($before);

    $this->get(route('invoices.pdf', $invoice))->assertOk();

    expect(InvoiceLine::query()->count())->toBe($before);
});

test('the synthetic line names the deal', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'title' => 'TechCorp Infra Expansion']);
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-003', 'amount' => '85000.00', 'deal_id' => $deal->id, 'status' => InvoiceStatus::Sent]);

    expect(linesPdfBodyRows(linesPdfHtml($invoice)))->toBe([['TechCorp Infra Expansion', '1', '$85,000.00', '$85,000.00']]);
});

test('displayLines returns the stored lines when there are some', function () {
    $invoice = Invoice::query()->with('lines')->findOrFail($this->invoice->id);

    expect($invoice->displayLines())->toHaveCount(3)
        ->and($invoice->displayLines()->every(fn (InvoiceLine $line): bool => $line->exists))->toBeTrue();
});

test('the invoice currency is used for every line', function () {
    $invoice = Invoice::factory()->inCurrency(Currency::Eur)->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'invoice_number' => 'INV-2026-004',
        'amount' => '0.00',
        'amount_paid' => 0,
        'status' => InvoiceStatus::Draft,
    ]);
    app(InvoiceLines::class)->replace($invoice, [['description' => 'Audit', 'quantity' => '2', 'unit_price' => '99.99']]);

    $html = linesPdfHtml($invoice);

    expect(linesPdfBodyRows($html))->toBe([['Audit', '2', '€99.99', '€199.98']])
        ->and($html)->not->toContain('$');
});

test('the quantity is shown for people', function (string $stored, string $shown) {
    expect((new InvoiceLine(['quantity' => $stored]))->displayQuantity())->toBe($shown);
})->with([
    ['1.00', '1'],
    ['1.50', '1.5'],
    ['0.33', '0.33'],
    ['100.00', '100'],
    ['12345.50', '12,345.5'],
    ['99999999.99', '99,999,999.99'],
]);

test('100 lines download over several pages', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-005']);
    app(InvoiceLines::class)->replace($invoice, array_map(
        fn (int $number): array => ['description' => "Line {$number}", 'quantity' => '1', 'unit_price' => '1.00'],
        range(1, 100),
    ));

    $html = linesPdfHtml($invoice);

    expect(linesPdfBodyRows($html))->toHaveCount(100)
        ->and(strpos($html, 'Line 1<'))->toBeLessThan(strpos($html, 'Line 100<'))
        ->and(linesPdfFooterCell($html, 'Subtotal'))->toBe('$100.00');

    $this->get(route('invoices.pdf', $invoice))->assertOk()->assertHeader('content-type', 'application/pdf');
});

/**
 * @return array<int, array{description: string, quantity: string, unit_price: string, tax_rate: string}>
 */
function linesPdfTaxedLines(): array
{
    return [
        ['description' => 'Audit', 'quantity' => '1', 'unit_price' => '100.00', 'tax_rate' => '20'],
        ['description' => 'Books', 'quantity' => '2', 'unit_price' => '25.00', 'tax_rate' => '5.5'],
        ['description' => 'Exempt fee', 'quantity' => '1', 'unit_price' => '10.00', 'tax_rate' => '0'],
    ];
}

/**
 * @return array<int, string>
 */
function linesPdfFooterLabels(string $html): array
{
    preg_match('#<tfoot>(.*?)</tfoot>#s', $html, $foot);
    preg_match_all('#<tr>\s*<td[^>]*>\s*(.*?)\s*</td>#s', $foot[1] ?? '', $labels);

    return array_map('trim', $labels[1]);
}

test('a taxed invoice prints the rate per line, the subtotal, one row per rate and the total', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-010']);
    app(InvoiceLines::class)->replace($invoice, linesPdfTaxedLines());

    $html = linesPdfHtml($invoice);

    expect(linesPdfHeaders($html))->toBe(['Description', 'Qty', 'Unit Price', 'Tax', 'Amount'])
        ->and(linesPdfBodyRows($html))->toBe([
            ['Audit', '1', '$100.00', '20%', '$100.00'],
            ['Books', '2', '$25.00', '5.5%', '$50.00'],
            ['Exempt fee', '1', '$10.00', '0%', '$10.00'],
        ])
        ->and(linesPdfFooterCell($html, 'Subtotal'))->toBe('$160.00')
        ->and(linesPdfFooterCell($html, 'Tax 5.5%'))->toBe('$2.75')
        ->and(linesPdfFooterCell($html, 'Tax 20%'))->toBe('$20.00')
        ->and(linesPdfFooterCell($html, 'Total'))->toBe('$182.75')
        ->and(linesPdfFooterCell($html, 'Balance Due'))->toBe('$182.75')
        ->and($html)->toContain('<td colspan="4">Subtotal</td>')
        ->and($html)->not->toContain('Tax 0%')
        ->and($html)->not->toContain('Amount Paid')
        ->and(linesPdfFooterLabels($html))->toBe(['Subtotal', 'Tax 5.5%', 'Tax 20%', 'Total', 'Balance Due']);

    $this->get(route('invoices.pdf', $invoice))->assertOk()->assertHeader('content-type', 'application/pdf');
});

test('paid and balance on a taxed invoice are gross', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-011']);
    app(InvoiceLines::class)->replace($invoice, linesPdfTaxedLines());
    $invoice->forceFill(['status' => InvoiceStatus::Sent])->save();
    app(InvoiceLedger::class)->record($invoice, InvoicePaymentKind::Payment, '82.75', '2026-11-20', PaymentMethod::BankTransfer, null, $this->olga);

    $html = linesPdfHtml($invoice);

    expect(linesPdfFooterCell($html, 'Total'))->toBe('$182.75')
        ->and(linesPdfFooterCell($html, 'Amount Paid'))->toBe('- $82.75')
        ->and(linesPdfFooterCell($html, 'Balance Due'))->toBe('$100.00')
        ->and($html)->toContain('<td colspan="4" style="border-top: none; color: #15803d;">Amount Paid</td>');
});

test('lines at the same rate give one tax row, rounded per line', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-012']);
    app(InvoiceLines::class)->replace($invoice, array_map(
        fn (string $name): array => ['description' => $name, 'quantity' => '1', 'unit_price' => '0.10', 'tax_rate' => '5.5'],
        ['A', 'B', 'C'],
    ));

    $html = linesPdfHtml($invoice);

    expect(linesPdfFooterCell($html, 'Subtotal'))->toBe('$0.30')
        ->and(linesPdfFooterCell($html, 'Tax 5.5%'))->toBe('$0.03')
        ->and(linesPdfFooterCell($html, 'Total'))->toBe('$0.33')
        ->and(array_filter(linesPdfFooterLabels($html), fn (string $label): bool => str_starts_with($label, 'Tax ')))->toHaveCount(1);
});

test('a rate whose tax rounds to zero still gets its row', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-013']);
    app(InvoiceLines::class)->replace($invoice, [['description' => 'Tiny', 'quantity' => '1', 'unit_price' => '0.04', 'tax_rate' => '10']]);

    $html = linesPdfHtml($invoice);

    expect(linesPdfBodyRows($html))->toBe([['Tiny', '1', '$0.04', '10%', '$0.04']])
        ->and(linesPdfFooterCell($html, 'Tax 10%'))->toBe('$0.00')
        ->and(linesPdfFooterCell($html, 'Total'))->toBe('$0.04');
});

test('the invoice currency is used for the tax rows', function () {
    $invoice = Invoice::factory()->inCurrency(Currency::Eur)->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'invoice_number' => 'INV-2026-014',
        'amount' => '0.00',
        'amount_paid' => 0,
        'status' => InvoiceStatus::Draft,
    ]);
    app(InvoiceLines::class)->replace($invoice, linesPdfTaxedLines());

    $html = linesPdfHtml($invoice);

    expect(linesPdfFooterCell($html, 'Subtotal'))->toBe('€160.00')
        ->and(linesPdfFooterCell($html, 'Tax 5.5%'))->toBe('€2.75')
        ->and(linesPdfFooterCell($html, 'Tax 20%'))->toBe('€20.00')
        ->and(linesPdfFooterCell($html, 'Total'))->toBe('€182.75')
        ->and($html)->not->toContain('$');
});

test('an untaxed invoice prints exactly as before', function () {
    $html = linesPdfHtml($this->invoice);

    expect(linesPdfHeaders($html))->toBe(['Description', 'Qty', 'Unit Price', 'Amount'])
        ->and($html)->not->toContain('>Tax<')
        ->and(linesPdfFooterLabels($html))->toBe(['Subtotal', 'Balance Due'])
        ->and($html)->not->toContain('colspan="4"');
});

test('the PDF prints the stored taxes, never recomputed ones', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-015']);
    app(InvoiceLines::class)->replace($invoice, linesPdfTaxedLines());
    Invoice::query()->whereKey($invoice->id)->update(['tax_total' => '30.00', 'amount' => '190.00']);

    $html = linesPdfHtml($invoice);

    expect(linesPdfFooterCell($html, 'Subtotal'))->toBe('$160.00')
        ->and(linesPdfFooterCell($html, 'Total'))->toBe('$190.00')
        ->and(linesPdfFooterCell($html, 'Tax 20%'))->toBe('$20.00');
});

test('the tax breakdown groups the stored line taxes by rate and skips rate 0', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-016']);
    app(InvoiceLines::class)->replace($invoice, [...linesPdfTaxedLines(), ['description' => 'More', 'quantity' => '1', 'unit_price' => '50.00', 'tax_rate' => '20']]);
    $invoice = Invoice::query()->with('lines')->findOrFail($invoice->id);

    expect($invoice->taxBreakdown())->toBe([['rate' => '5.5%', 'tax' => '2.75'], ['rate' => '20%', 'tax' => '30.00']])
        ->and(Invoice::query()->with('lines')->findOrFail($this->invoice->id)->taxBreakdown())->toBe([]);
});

test('the tax rate is shown for people', function (string $stored, string $shown) {
    expect((new InvoiceLine(['tax_rate' => $stored]))->displayTaxRate())->toBe($shown);
})->with([
    ['20.00', '20%'],
    ['5.50', '5.5%'],
    ['0.00', '0%'],
    ['100.00', '100%'],
    ['10.00', '10%'],
    ['12.50', '12.5%'],
    ['0.01', '0.01%'],
]);
