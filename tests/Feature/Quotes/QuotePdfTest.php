<?php

use App\Enums\Currency;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Quotes\Pages\ListQuotes;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Models\Address;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\PipelineStage;
use App\Models\Quote;
use App\Models\User;
use App\Services\Quotes\QuoteLines;
use App\Services\Quotes\QuotePdf;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/*
 * FEAT-227: the quote PDF.
 */

beforeEach(function () {
    Repeater::fake();

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com', 'name' => 'Olga']);
    $this->acme = Organization::factory()->timezone('UTC')->create([
        'name' => 'Acme Studio',
        'created_by' => $this->olga->id,
        'bank_details' => null,
        'invoice_footer' => null,
    ]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->contact = Contact::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Zoé Martin',
        'email' => 'zoe@client.test',
        'phone' => '+216 71 000 000',
    ]);

    $this->makeQuote = function (array $attributes = [], ?array $lines = null): Quote {
        $quote = Quote::factory()->create([
            'organization_id' => $this->acme->id,
            'contact_id' => $this->contact->id,
            'company_id' => null,
            'deal_id' => null,
            'quote_number' => 'Q-2026-001',
            'status' => QuoteStatus::Draft,
            'amount' => '0.00',
            'issued_at' => '2026-12-09',
            'valid_until' => '2027-01-08',
            'created_by' => $this->olga->id,
            'tax_exempt_note' => null,
            'notes' => null,
            ...$attributes,
        ]);

        if ($lines !== null) {
            app(QuoteLines::class)->replace($quote, $lines);
        }

        return $quote->refresh();
    };

    $this->quote = ($this->makeQuote)([], [
        ['description' => 'Discovery workshop', 'quantity' => '1.5', 'unit_price' => '33.33'],
        ['description' => 'Hosting', 'quantity' => '3', 'unit_price' => '1200'],
        ['description' => 'Rounding check', 'quantity' => '0.33', 'unit_price' => '0.15'],
    ]);
});

function quotePdfHtml(Quote $quote): string
{
    return view('pdf.quote', QuotePdf::viewData(Quote::query()->findOrFail($quote->id)))->render();
}

function quotePdfText(string $html): string
{
    $html = preg_replace('#<(style|script)\b.*?</\1>#s', '', $html);

    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
}

/**
 * @return array<int, array<int, string>>
 */
function quotePdfBodyRows(string $html): array
{
    preg_match('#<tbody>(.*?)</tbody>#s', $html, $body);
    preg_match_all('#<tr>(.*?)</tr>#s', $body[1] ?? '', $rows);

    return array_map(function (string $row): array {
        preg_match_all('#<td[^>]*>(.*?)</td>#s', $row, $cells);

        return array_map(fn (string $cell): string => trim(html_entity_decode(strip_tags($cell))), $cells[1]);
    }, $rows[1]);
}

/**
 * @return array<int, array<int, string>>
 */
function quotePdfFooterRows(string $html): array
{
    preg_match('#<tfoot>(.*?)</tfoot>#s', $html, $foot);
    preg_match_all('#<tr>(.*?)</tr>#s', $foot[1] ?? '', $rows);

    return array_map(function (string $row): array {
        preg_match_all('#<td[^>]*>(.*?)</td>#s', $row, $cells);

        return array_map(fn (string $cell): string => trim(html_entity_decode(strip_tags($cell))), $cells[1]);
    }, $rows[1]);
}

/**
 * @return array<int, string>
 */
function quotePdfHeaders(string $html): array
{
    preg_match('#<thead>(.*?)</thead>#s', $html, $head);
    preg_match_all('#<th[^>]*>(.*?)</th>#s', $head[1] ?? '', $cells);

    return array_map('trim', $cells[1]);
}

test('the owner downloads the PDF', function () {
    $response = $this->get(route('quotes.pdf', $this->quote));

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    expect($response->headers->get('content-disposition'))->toContain('attachment')->toContain('filename=Q-2026-001.pdf')
        ->and(str_starts_with($response->getContent(), '%PDF'))->toBeTrue();
});

test('the PDF content', function () {
    $html = quotePdfHtml($this->quote);
    $text = quotePdfText($html);

    expect($text)->toContain('QUOTE')->toContain('Q-2026-001')->toContain('Issue Date Dec 9, 2026')->toContain('Valid Until Jan 8, 2027')
        ->and(quotePdfBodyRows($html))->toBe([
            ['Discovery workshop', '1.5', '$33.33', '$50.00'],
            ['Hosting', '3', '$1,200.00', '$3,600.00'],
            ['Rounding check', '0.33', '$0.15', '$0.05'],
        ])
        ->and(quotePdfHeaders($html))->toBe(['Description', 'Qty', 'Unit Price', 'Amount'])
        ->and(quotePdfFooterRows($html))->toBe([['Total', '$3,650.05']])
        ->and($text)->not->toContain('INVOICE')->not->toContain('Due Date')->not->toContain('Payment Terms')
        ->not->toContain('Amount Paid')->not->toContain('Balance Due');
});

test('a taxed EUR quote', function () {
    $quote = ($this->makeQuote)(['quote_number' => 'Q-2026-002', 'currency' => Currency::Eur], [
        invoiceLineState('Audit', '1', '100.00', '20'),
        invoiceLineState('Books', '2', '25.00', '5.5'),
        invoiceLineState('Exempt fee', '1', '10.00', '0'),
    ]);

    $html = quotePdfHtml($quote);

    expect(quotePdfHeaders($html))->toBe(['Description', 'Qty', 'Unit Price', 'Tax', 'Amount'])
        ->and(quotePdfBodyRows($html)[0])->toBe(['Audit', '1', '€100.00', '20%', '€100.00'])
        ->and(quotePdfFooterRows($html))->toBe([
            ['Subtotal', '€160.00'],
            ['Tax 5.5%', '€2.75'],
            ['Tax 20%', '€20.00'],
            ['Total', '€182.75'],
        ]);
});

test('a quote without lines', function () {
    $quote = ($this->makeQuote)(['quote_number' => 'Q-2026-003']);

    $html = quotePdfHtml($quote);

    expect(quotePdfText($html))->toContain('No lines yet.')
        ->and(quotePdfBodyRows($html))->toBe([['No lines yet.']])
        ->and(quotePdfFooterRows($html))->toBe([['Total', '$0.00']]);
});

test('billed to a company with its live address', function () {
    $address = Address::factory()->create([
        'organization_id' => $this->acme->id,
        'street' => '12 Rue de Marseille',
        'zip' => '1000',
        'city' => 'Tunis',
        'country' => 'Tunisia',
    ]);
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA', 'address_id' => $address->id]);
    $quote = ($this->makeQuote)(['company_id' => $company->id, 'quote_number' => 'Q-2026-004'], [invoiceLineState()]);
    $quote->update(['status' => QuoteStatus::Sent]);

    $text = quotePdfText(quotePdfHtml($quote));

    expect($text)->toMatch('/Globex SA 12 Rue de Marseille 1000 Tunis Tunisia Attn: Zoé Martin zoe@client\.test \+216 71 000 000/')
        ->and(quotePdfHtml($quote))->toContain('<strong>Globex SA</strong>');

    $address->update(['street' => '3 Avenue Habib Bourguiba']);

    $text = quotePdfText(quotePdfHtml($quote));

    expect($text)->toContain('3 Avenue Habib Bourguiba')->not->toContain('12 Rue de Marseille');
});

test('company only, contact only and deleted parties', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA', 'address_id' => null]);

    $companyOnly = ($this->makeQuote)(['company_id' => $company->id, 'contact_id' => null, 'quote_number' => 'Q-2026-005'], [invoiceLineState()]);
    $html = quotePdfHtml($companyOnly);
    expect($html)->toContain('<strong>Globex SA</strong>')->and(quotePdfText($html))->not->toContain('Attn:');

    expect(quotePdfHtml($this->quote))->toContain('<strong>Zoé Martin</strong>');

    $both = ($this->makeQuote)(['company_id' => $company->id, 'quote_number' => 'Q-2026-006'], [invoiceLineState()]);
    $company->delete();
    $this->contact->delete();

    $text = quotePdfText(quotePdfHtml($both));

    expect($text)->toContain('Globex SA')->toContain('Zoé Martin')->not->toContain('(deleted)');
});

test('deal, notes, VAT note and seller', function () {
    $this->acme->update([
        'legal_name' => 'Acme Studio SARL',
        'address_line' => '5 Place Bellecour',
        'zip' => '69002',
        'city' => 'Lyon',
        'country' => 'France',
        'tax_id' => 'FR12345678901',
    ]);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'title' => 'Website redesign']);
    $quote = ($this->makeQuote)([
        'deal_id' => $deal->id,
        'notes' => 'Valid for the 2027 budget',
        'tax_exempt_note' => 'TVA non applicable, art. 293 B du CGI',
        'quote_number' => 'Q-2026-007',
    ], [invoiceLineState()]);

    $text = quotePdfText(quotePdfHtml($quote));

    expect($text)->toContain('Related Deal Website redesign')->toContain('Valid for the 2027 budget')
        ->toContain('TVA non applicable, art. 293 B du CGI')
        ->toContain('Acme Studio SARL 5 Place Bellecour 69002 Lyon France Tax ID: FR12345678901');
});

test('every role downloads', function (OrganizationRole $role) {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->acme->members()->attach($user->id, ['role' => $role->value]);

    $this->actingAs($user)->get(route('quotes.pdf', $this->quote))->assertOk()->assertHeader('content-type', 'application/pdf');
})->with([OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Member, OrganizationRole::Viewer]);

test('the View page and the list carry the PDF link', function () {
    $viewer = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->acme->members()->attach($viewer->id, ['role' => OrganizationRole::Viewer->value]);

    foreach ([$this->olga, $viewer] as $user) {
        $this->actingAs($user);

        Livewire::test(ViewQuote::class, ['record' => $this->quote->getRouteKey()])
            ->assertActionVisible('downloadPdf')
            ->assertActionHasUrl('downloadPdf', route('quotes.pdf', $this->quote))
            ->assertActionShouldOpenUrlInNewTab('downloadPdf');

        Livewire::test(ListQuotes::class)
            ->assertActionHasUrl(TestAction::make('downloadPdf')->table($this->quote), route('quotes.pdf', $this->quote));
    }
});

test('bank details and footer, like the invoice', function () {
    $this->acme->update(['bank_details' => 'IBAN FR76 3000 6000 0112 3456 7890 189', 'invoice_footer' => 'SIRET 123 456 789 00012']);

    $text = quotePdfText(quotePdfHtml($this->quote));

    expect($text)->toContain('Bank Details IBAN FR76 3000 6000 0112 3456 7890 189')->toContain('SIRET 123 456 789 00012')
        ->toContain('Acme Studio · Q-2026-001');

    $this->acme->update(['bank_details' => null, 'invoice_footer' => null]);

    $text = quotePdfText(quotePdfHtml($this->quote));

    expect($text)->not->toContain('Bank Details')->not->toContain('SIRET')->toContain('Acme Studio · Q-2026-001');
});

test('the status badge for every status', function (QuoteStatus $status) {
    $this->quote->update(['status' => $status]);

    expect(quotePdfHtml($this->quote))->toMatch('/<span class="status-badge status-'.$status->value.'">\s*'.$status->getLabel().'\s*<\/span>/');
})->with(QuoteStatus::cases());

test('the deal name without its stage', function () {
    $stage = PipelineStage::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Negotiation']);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'title' => 'Website redesign', 'pipeline_stage_id' => $stage->id]);
    $this->quote->update(['deal_id' => $deal->id]);

    $text = quotePdfText(quotePdfHtml($this->quote));

    expect($text)->toContain('Related Deal Website redesign')->not->toContain('Negotiation');
});

test('the file name is safe', function (string $number, string $expected) {
    $this->quote->quote_number = $number;

    expect(QuotePdf::fileName($this->quote))->toBe(str_replace('{id}', (string) $this->quote->id, $expected));
})->with([
    ['Q-2026-001', 'Q-2026-001.pdf'],
    ['../../etc/passwd', 'etc-passwd.pdf'],
    ['Devis été #4', 'Devis-t-4.pdf'],
    ['///', 'quote-{id}.pdf'],
]);
