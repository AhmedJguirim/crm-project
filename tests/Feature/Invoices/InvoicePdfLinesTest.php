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
