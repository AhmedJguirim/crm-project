<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;

/*
 * FEAT-163: hostile line text on the invoice PDF.
 */

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->acme->id])->id,
        'invoice_number' => 'INV-2026-001',
        'amount' => '0.00',
        'amount_paid' => 0,
        'status' => InvoiceStatus::Draft,
        'due_at' => '2026-12-01',
        'paid_at' => null,
    ]);

    $this->writeLine = fn (string $description) => app(InvoiceLines::class)->replace($this->invoice, [
        ['description' => $description, 'quantity' => '1', 'unit_price' => '10.00'],
    ]);

    $this->pdfHtml = fn (): string => view('pdf.invoice', [
        'invoice' => ($invoice = Invoice::query()->findOrFail($this->invoice->id))->load(['contact', 'deal.pipelineStage', 'organization', 'lines']),
        'organization' => $invoice->organization,
        'logoDataUri' => null,
    ])->render();
});

function linesAbuseImageCount(string $content): int
{
    return substr_count($content, '/Subtype /Image');
}

test('markup in a description is printed as text', function () {
    ($this->writeLine)('<img src="https://evil.test/x.png"> & <b>bold</b>');

    $html = ($this->pdfHtml)();

    expect($html)->toContain('&lt;img src=&quot;https://evil.test/x.png&quot;&gt; &amp; &lt;b&gt;bold&lt;/b&gt;')
        ->and($html)->not->toContain('<img src="https://evil.test')
        ->and($html)->not->toContain('<b>bold</b>');

    $response = $this->get(route('invoices.pdf', $this->invoice));

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(linesAbuseImageCount($response->getContent()))->toBe(0)
        ->and(InvoiceLine::query()->count())->toBe(1);
});

test('a 255-character description without spaces still downloads', function () {
    ($this->writeLine)(str_repeat('W', 255));

    expect(($this->pdfHtml)())->toContain('<td class="line-description">'.str_repeat('W', 255).'</td>');

    $this->get(route('invoices.pdf', $this->invoice))->assertOk()->assertHeader('content-type', 'application/pdf');
});

test('another organization member cannot read the lines', function () {
    ($this->writeLine)('Discovery workshop');

    $gus = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'gus@example.com']);
    $other = Organization::factory()->create(['created_by' => $gus->id]);
    $other->members()->attach($gus->id, ['role' => OrganizationRole::Owner->value]);

    $response = $this->actingAs($gus)->get(route('invoices.pdf', $this->invoice));

    $response->assertForbidden();
    expect($response->getContent())->not->toContain('Discovery workshop');
});
