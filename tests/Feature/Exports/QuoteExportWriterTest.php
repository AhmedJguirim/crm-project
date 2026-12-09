<?php

use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Enums\InvoiceStatus;
use App\Enums\QuoteStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use App\Services\Imports\TextPreservingExcelReader;
use App\Services\QuoteExportWriter;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Spatie\SimpleExcel\SimpleExcelReader;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-09 09:30:00', 'UTC'));

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->writer = fn (string $timezone = 'Europe/Paris'): QuoteExportWriter => new QuoteExportWriter($timezone);

    $this->quote = fn (array $attributes = []): Quote => Quote::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => null,
        'company_id' => Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Default Co'])->id,
        'quote_number' => 'Q-2026-0001',
        'amount' => '1200.00',
        'tax_total' => '200.00',
        'currency' => Currency::Eur,
        'issued_at' => '2026-12-01',
        'valid_until' => '2026-12-31',
        'notes' => null,
        ...$attributes,
    ]);

    $this->load = fn (Quote $quote): Quote => Quote::query()
        ->with(['contact', 'company', 'deal', 'creator', 'convertedInvoice'])
        ->findOrFail($quote->id);

    $this->cells = fn (Quote $quote, ExportFormat $format = ExportFormat::Csv): array => array_combine(
        QuoteExportWriter::COLUMNS,
        ($this->writer)()->row(($this->load)($quote), $format),
    );
});

it('names the timezone on the three timestamps only', function () {
    expect(($this->writer)()->headers())->toBe([
        'id', 'number', 'status', 'currency', 'subtotal', 'tax', 'amount', 'issued on', 'valid until',
        'contact id', 'contact', 'contact email', 'deal id', 'deal', 'company id', 'company', 'created by',
        'converted invoice id', 'converted invoice', 'converted at (Europe/Paris)', 'notes', 'tax exempt note',
        'created at (Europe/Paris)', 'updated at (Europe/Paris)',
    ])->and(($this->writer)()->headers())->toHaveCount(24);
});

it('writes a converted quote with every link, in CSV', function () {
    $ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
    $company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Analytical Engines']);
    $deal = Deal::factory()->inStage('Negotiating')->create(['organization_id' => $this->org->id, 'created_by' => $this->user->id, 'title' => 'Engine for Ada']);
    $olga = User::factory()->create(['email' => 'olga@example.test']);
    $invoice = Invoice::factory()->create(['organization_id' => $this->org->id, 'invoice_number' => 'INV-2026-0007', 'status' => InvoiceStatus::Draft]);
    $quote = ($this->quote)([
        'status' => QuoteStatus::Accepted,
        'contact_id' => $ada->id,
        'company_id' => $company->id,
        'deal_id' => $deal->id,
        'created_by' => $olga->id,
        'notes' => 'Phase 1',
        'tax_exempt_note' => null,
        'converted_invoice_id' => $invoice->id,
        'converted_at' => '2026-12-09 09:30:00',
    ]);

    $cells = ($this->cells)($quote);

    expect($cells)->toBe([
        'id' => $quote->id, 'number' => 'Q-2026-0001', 'status' => 'Accepted', 'currency' => 'EUR',
        'subtotal' => '1000.00', 'tax' => '200.00', 'amount' => '1200.00',
        'issued on' => '01-12-2026', 'valid until' => '31-12-2026',
        'contact id' => $ada->id, 'contact' => 'Ada Lovelace', 'contact email' => 'ada@example.test',
        'deal id' => $deal->id, 'deal' => 'Engine for Ada',
        'company id' => $company->id, 'company' => 'Analytical Engines',
        'created by' => 'olga@example.test',
        'converted invoice id' => $invoice->id, 'converted invoice' => 'INV-2026-0007',
        'converted at' => '09-12-2026 10:30', 'notes' => 'Phase 1', 'tax exempt note' => '',
        'created at' => '09-12-2026 10:30', 'updated at' => '09-12-2026 10:30',
    ]);
});

it('writes money as number cells in an xlsx', function () {
    $cells = ($this->cells)(($this->quote)(), ExportFormat::Xlsx);

    expect($cells['subtotal'])->toBe(1000.0)
        ->and($cells['tax'])->toBe(200.0)
        ->and($cells['amount'])->toBe(1200.0);
});

it('writes empty cells for what a draft quote does not have', function () {
    $company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Analytical Engines']);
    $quote = ($this->quote)(['company_id' => $company->id, 'status' => QuoteStatus::Draft]);

    $cells = ($this->cells)($quote);

    expect(array_intersect_key($cells, array_flip(['contact id', 'contact', 'contact email', 'deal id', 'deal', 'created by', 'converted invoice id', 'converted invoice', 'converted at', 'notes', 'tax exempt note'])))
        ->each->toBe('')
        ->and($cells['company id'])->toBe($company->id)
        ->and($cells['status'])->toBe('Draft');
});

it('keeps the names of a soft-deleted contact and company', function () {
    $ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
    $company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Analytical Engines']);
    $quote = ($this->quote)(['contact_id' => $ada->id, 'company_id' => $company->id]);
    $ada->delete();
    $company->delete();

    $cells = ($this->cells)($quote);

    expect($cells['contact id'])->toBe($ada->id)
        ->and($cells['contact'])->toBe('Ada Lovelace')
        ->and($cells['contact email'])->toBe('ada@example.test')
        ->and($cells['company id'])->toBe($company->id)
        ->and($cells['company'])->toBe('Analytical Engines');
});

it('writes empty invoice cells but keeps the conversion time when the converted invoice was deleted', function () {
    $invoice = Invoice::factory()->create(['organization_id' => $this->org->id, 'invoice_number' => 'INV-2026-0007']);
    $quote = ($this->quote)(['status' => QuoteStatus::Accepted, 'converted_invoice_id' => $invoice->id, 'converted_at' => '2026-12-09 09:30:00']);
    $invoice->delete();

    $cells = ($this->cells)($quote);

    expect($quote->fresh()->converted_invoice_id)->toBeNull()
        ->and($cells['converted invoice id'])->toBe('')
        ->and($cells['converted invoice'])->toBe('')
        ->and($cells['converted at'])->toBe('09-12-2026 10:30');
});

it('writes empty deal cells when the deal no longer exists', function () {
    $deal = Deal::factory()->inStage('Negotiating')->create(['organization_id' => $this->org->id, 'created_by' => $this->user->id]);
    $quote = ($this->quote)(['deal_id' => $deal->id]);
    $deal->delete();

    $cells = ($this->cells)($quote);

    expect($cells['deal id'])->toBe('')
        ->and($cells['deal'])->toBe('');
});

it('neutralises a formula in a CSV and keeps it as text in an xlsx', function (string $notes) {
    $quote = ($this->quote)(['notes' => $notes]);
    $csvPath = tempnam(sys_get_temp_dir(), 'quote-export').'.csv';
    $xlsxPath = tempnam(sys_get_temp_dir(), 'quote-export').'.xlsx';

    ($this->writer)()->write($csvPath, ExportFormat::Csv, [[($this->load)($quote)]]);
    $count = ($this->writer)()->write($xlsxPath, ExportFormat::Xlsx, [[($this->load)($quote)]]);

    $csv = SimpleExcelReader::create($csvPath, 'csv')->getRows()->first();
    $xlsx = TextPreservingExcelReader::create($xlsxPath, 'xlsx')->getRows()->first();
    unlink($csvPath);
    unlink($xlsxPath);

    expect($count)->toBe(1)
        ->and($csv['notes'])->toBe("'{$notes}")
        ->and($xlsx['notes'])->toBe($notes);
})->with(['=HYPERLINK("x")', '@SUM(A1)', '+cmd|calc', '-1+1']);

it('neutralises a formula in the contact and company cells of a CSV', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => '+cmd|calc', 'email' => 'ann@example.com']);
    $company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => '=1+1']);
    $quote = ($this->quote)(['contact_id' => $contact->id, 'company_id' => $company->id]);

    $cells = ($this->cells)($quote);

    expect($cells['contact'])->toBe("'+cmd|calc")
        ->and($cells['company'])->toBe("'=1+1");
});
