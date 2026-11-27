<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Support\OrganizationLogo;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * FEAT-161: billing values are printed as text, only logos under organization-logos/ are read, and another
 * organization's details never reach this PDF.
 */

beforeEach(function () {
    Storage::fake('local');

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->gus = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'gus@example.com']);
    $this->vic = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'vic@example.com']);

    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->vic->id, ['role' => OrganizationRole::Viewer->value]);

    $this->globex = Organization::factory()->timezone('UTC')->withBillingDetails()->create([
        'name' => 'Globex',
        'legal_name' => 'Globex Legal SA',
        'created_by' => $this->gus->id,
    ]);
    $this->globex->members()->attach($this->gus->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin']);
    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $contact->id,
        'invoice_number' => 'INV-2026-001',
        'status' => InvoiceStatus::Sent,
    ]);
});

function abusePdfHtml(Invoice $invoice): string
{
    $organization = $invoice->organization()->first();

    return view('pdf.invoice', [
        'invoice' => $invoice->load(['contact', 'deal.pipelineStage', 'organization']),
        'organization' => $organization,
        'logoDataUri' => OrganizationLogo::dataUri($organization),
    ])->render();
}

test('billing values with HTML are printed as text', function () {
    $this->acme->forceFill([
        'legal_name' => '<b>Hijack</b>',
        'bank_details' => '<img src="file:///etc/passwd">',
        'invoice_footer' => '<script>x</script>',
    ])->save();

    $html = abusePdfHtml($this->invoice->fresh());

    expect($html)->toContain('&lt;b&gt;Hijack&lt;/b&gt;')
        ->toContain('&lt;img src=&quot;file:///etc/passwd&quot;&gt;')
        ->toContain('&lt;script&gt;x&lt;/script&gt;')
        ->not->toContain('<b>Hijack')
        ->not->toContain('<img src="file:')
        ->not->toContain('<script>x');

    $response = $this->get(route('invoices.pdf', $this->invoice));

    $response->assertOk();
    expect(substr_count($response->getContent(), '/Subtype /Image'))->toBe(0);
});

test('seller address and tax id with HTML are printed as text', function () {
    $this->acme->forceFill([
        'address_line' => '<i>Street</i>',
        'tax_id' => '"><script>y</script>',
    ])->save();

    expect(abusePdfHtml($this->invoice->fresh()))
        ->toContain('&lt;i&gt;Street&lt;/i&gt;')
        ->toContain('&lt;script&gt;y&lt;/script&gt;')
        ->not->toContain('<i>Street')
        ->not->toContain('<script>y');
});

test('a logo path outside organization-logos is never read', function (string $path) {
    $png = UploadedFile::fake()->image('logo.png', 400, 100)->getContent();
    Storage::disk('local')->put(ltrim($path, '/'), $png);

    $this->acme->forceFill(['logo_path' => $path])->save();

    expect(OrganizationLogo::dataUri($this->acme->fresh()))->toBeNull();

    $response = $this->get(route('invoices.pdf', $this->invoice));

    $response->assertOk();
    expect(substr_count($response->getContent(), '/Subtype /Image'))->toBe(0);
})->with([
    'another folder' => fn () => 'exports/contacts-o1-u1-'.str_repeat('a', 40).'.png',
    'dot dot' => 'organization-logos/../exports/logo.png',
    'sub folder' => 'organization-logos/sub/logo.png',
    'hidden file' => 'organization-logos/.hidden.png',
    'leading slash' => '/organization-logos/logo.png',
]);

test('another organization\'s details and logo never reach this PDF', function () {
    Storage::disk('local')->put('organization-logos/globex.png', UploadedFile::fake()->image('g.png', 400, 100)->getContent());
    $this->globex->forceFill(['logo_path' => 'organization-logos/globex.png'])->save();

    $html = abusePdfHtml($this->invoice->fresh());

    expect($html)->not->toContain('Globex Legal SA')
        ->not->toContain('FR40303265045')
        ->not->toContain('class="org-logo"');

    $this->get(route('invoices.pdf', $this->invoice))->assertOk();

    $this->actingAs($this->vic)->get(route('invoices.pdf', $this->invoice))->assertOk();
    $this->actingAs($this->gus)->get(route('invoices.pdf', $this->invoice))->assertForbidden();
});
