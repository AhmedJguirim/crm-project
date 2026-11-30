<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * FEAT-165: the invoice lines and the total on the View page.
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

function invoiceViewText(string $html): string
{
    $html = preg_replace('#<(style|script)\b.*?</\1>#s', '', $html);

    return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
}

function invoiceViewPageText(Invoice $invoice): string
{
    return invoiceViewText(Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])->assertSuccessful()->html());
}

test('the View page shows one row per line in position order, then the total', function () {
    $text = invoiceViewPageText($this->invoice);

    expect($text)->toMatch('/Lines Description Quantity Unit price Tax rate Total/')
        ->toMatch('/Description Discovery workshop Quantity 1\.5 Unit price \$33\.33 Tax rate 0% Line total \$50\.00 Description Hosting Quantity 3 Unit price \$1,200\.00 Tax rate 0% Line total \$3,600\.00 Description Rounding check Quantity 0\.33 Unit price \$0\.15 Tax rate 0% Line total \$0\.05 Subtotal \$3,650\.05 Tax \$0\.00 Total \$3,650\.05/');

    expect(strpos($text, 'Invoice Summary'))->toBeLessThan(strpos($text, 'Lines Description'));
});

test('the Lines section sits between Invoice Summary and Payments', function () {
    $this->invoice->update(['status' => InvoiceStatus::Sent]);
    InvoicePayment::factory()->create(['invoice_id' => $this->invoice->id, 'organization_id' => $this->acme->id, 'amount' => '10.00']);

    $text = invoiceViewPageText($this->invoice->fresh());

    expect(strpos($text, 'Invoice Summary'))->toBeLessThan(strpos($text, 'Lines Description'))
        ->and(strpos($text, 'Lines Description'))->toBeLessThan(strpos($text, 'Payments'));
});

test('the rows follow the position, not the insert order', function () {
    $positions = ['Discovery workshop' => 9, 'Hosting' => 7, 'Rounding check' => 5];

    foreach ($positions as $description => $position) {
        InvoiceLine::query()->where('invoice_id', $this->invoice->id)->where('description', $description)->update(['position' => $position]);
    }

    $text = invoiceViewPageText($this->invoice->fresh());

    expect($text)->toMatch('/Description Rounding check .*Description Hosting .*Description Discovery workshop /');
});

test('an invoice without stored lines shows the stand-in line and saves nothing', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-002', 'status' => InvoiceStatus::Sent, 'amount' => '1200.00']);
    $before = InvoiceLine::query()->count();

    $text = invoiceViewPageText($invoice);

    expect($text)->toMatch('/Description Invoice INV-2026-002 Quantity 1 Unit price \$1,200\.00 Tax rate 0% Line total \$1,200\.00 Subtotal \$1,200\.00 Tax \$0\.00 Total \$1,200\.00/')
        ->and(InvoiceLine::query()->count())->toBe($before);
});

test('the stand-in line names the deal', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->contact->id, 'title' => 'TechCorp Infra Expansion']);
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-003', 'status' => InvoiceStatus::Sent, 'amount' => '85000.00', 'deal_id' => $deal->id]);

    expect(invoiceViewPageText($invoice))->toMatch('/Description TechCorp Infra Expansion Quantity 1 Unit price \$85,000\.00 Tax rate 0% Line total \$85,000\.00 Subtotal \$85,000\.00 Tax \$0\.00 Total \$85,000\.00/');
});

test('the invoice currency is used on every money cell', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-004', 'currency' => Currency::Eur]);
    app(InvoiceLines::class)->replace($invoice, [['description' => 'Audit', 'quantity' => '2', 'unit_price' => '10.50']]);

    expect(invoiceViewPageText($invoice->fresh()))->toMatch('/Description Audit Quantity 2 Unit price €10\.50 Tax rate 0% Line total €21\.00 Subtotal €21\.00 Tax €0\.00 Total €21\.00/');
});

test('every role that can view the invoice sees the lines', function (OrganizationRole $role) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($user, ['role' => $role->value]);
    $this->actingAs($user);
    Filament::setTenant($this->acme);

    $html = $this->get(InvoiceResource::getUrl('view', ['record' => $this->invoice]))->assertOk()->getContent();

    expect(invoiceViewText($html))->toMatch('/Description Hosting Quantity 3 Unit price \$1,200\.00 Tax rate 0% Line total \$3,600\.00/');
})->with([
    'owner' => [OrganizationRole::Owner],
    'admin' => [OrganizationRole::Admin],
    'member' => [OrganizationRole::Member],
    'viewer' => [OrganizationRole::Viewer],
]);

test('a member of another organization cannot see the lines by forging the record id', function () {
    $bob = User::factory()->onboardingCompleted()->create(['email' => 'bob@example.com']);
    $globex = Organization::factory()->create(['name' => 'Globex', 'created_by' => $bob->id]);
    $globex->members()->attach($bob->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($bob);
    Filament::setTenant($globex);

    $content = $this->get(InvoiceResource::getUrl('view', ['record' => $this->invoice, 'tenant' => $globex]))->assertNotFound()->getContent();

    expect($content)->not->toContain('Discovery workshop');
});

test('the View page keeps the invoice and its lines untouched', function () {
    $lines = InvoiceLine::query()->orderBy('id')->get(['id', 'position', 'description', 'quantity', 'unit_price', 'line_total'])->toArray();
    $amount = $this->invoice->amount;

    invoiceViewPageText($this->invoice);

    expect(InvoiceLine::query()->orderBy('id')->get(['id', 'position', 'description', 'quantity', 'unit_price', 'line_total'])->toArray())->toBe($lines)
        ->and($this->invoice->fresh()->amount)->toBe($amount);
});

test('the Subtotal, Tax and Total are the stored figures of the invoice, never computed on the page', function () {
    Invoice::query()->whereKey($this->invoice->id)->update(['amount' => '999.00', 'tax_total' => '1.00']);

    expect(invoiceViewPageText($this->invoice->fresh()))->toMatch('/Subtotal \$998\.00 Tax \$1\.00 Total \$999\.00/');
});

test('the money columns are aligned to the end', function () {
    $html = Livewire::test(ViewInvoice::class, ['record' => $this->invoice->getRouteKey()])->assertSuccessful()->html();

    expect(preg_match_all('/<th[^>]*fi-align-end/s', $html))->toBe(4);
});

function viewTaxedLines(): array
{
    return [
        ['description' => 'Audit', 'quantity' => '1', 'unit_price' => '100.00', 'tax_rate' => '20'],
        ['description' => 'Books', 'quantity' => '2', 'unit_price' => '25.00', 'tax_rate' => '5.5'],
        ['description' => 'Exempt fee', 'quantity' => '1', 'unit_price' => '10.00', 'tax_rate' => '0'],
    ];
}

test('the View page shows the rate per line, then Subtotal, Tax and Total', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-010']);
    app(InvoiceLines::class)->replace($invoice, viewTaxedLines());

    $text = invoiceViewPageText($invoice->fresh());

    expect($text)->toMatch('/Lines Description Quantity Unit price Tax rate Total/')
        ->toContain('Description Audit Quantity 1 Unit price $100.00 Tax rate 20% Line total $100.00 Description Books Quantity 2 Unit price $25.00 Tax rate 5.5% Line total $50.00 Description Exempt fee Quantity 1 Unit price $10.00 Tax rate 0% Line total $10.00 Subtotal $160.00 Tax $22.75 Total $182.75');
});

test('the EUR taxed invoice shows the tax in euros', function () {
    $invoice = ($this->makeInvoice)(['invoice_number' => 'INV-2026-011', 'currency' => Currency::Eur]);
    app(InvoiceLines::class)->replace($invoice, viewTaxedLines());

    expect(invoiceViewPageText($invoice->fresh()))->toContain('Subtotal €160.00 Tax €22.75 Total €182.75');
});
