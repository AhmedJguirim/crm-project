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
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;

/*
 * FEAT-161: the seller block, logo, bank details and footer on the invoice PDF.
 */

beforeEach(function () {
    Storage::fake('local');

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin']);
    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'invoice_number' => 'INV-2026-001',
        'amount' => 1200,
        'status' => InvoiceStatus::Sent,
    ]);
});

function sellerPdfHtml(Invoice $invoice): string
{
    $organization = $invoice->organization()->first();

    return view('pdf.invoice', [
        'invoice' => $invoice->load(['contact', 'deal.pipelineStage', 'organization']),
        'organization' => $organization,
        'logoDataUri' => OrganizationLogo::dataUri($organization),
    ])->render();
}

function sellerPdfImageCount(string $content): int
{
    return substr_count($content, '/Subtype /Image');
}

function sellerPdfPutLogo(Organization $organization, string $path, string $bytes): void
{
    Storage::disk('local')->put($path, $bytes);
    $organization->forceFill(['logo_path' => $path])->save();
}

function sellerPdfBmp(): string
{
    ob_start();
    imagebmp(imagecreatetruecolor(40, 40));

    return (string) ob_get_clean();
}

function sellerPdfPng(int $width, int $height): string
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image, null, 9);

    return (string) ob_get_clean();
}

test('no billing details and no logo gives today\'s PDF', function () {
    $html = sellerPdfHtml($this->invoice);

    expect($html)->toContain('<div class="org-name">Acme Studio</div>')
        ->toContain('Acme Studio &middot; INV-2026-001')
        ->not->toContain('class="org-logo"')
        ->not->toContain('class="seller-details"')
        ->not->toContain('Tax ID:')
        ->not->toContain('Bank Details')
        ->not->toContain('class="footer-text"');

    $response = $this->get(route('invoices.pdf', $this->invoice));

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(sellerPdfImageCount($response->getContent()))->toBe(0);
});

test('every billing detail is printed', function () {
    $this->acme->forceFill(Arr::except(Organization::factory()->withBillingDetails()->make()->getAttributes(), ['name']))->save();

    $html = sellerPdfHtml($this->invoice->fresh());

    expect($html)->toContain('<div class="org-name">Acme Studio SARL</div>')
        ->toContain('Late payment: 40 EUR fixed fee and 3x the legal interest rate.')
        ->toContain('Acme Studio &middot; INV-2026-001');

    expect($html)->toMatch('/12 rue de la Paix<br>\s+75002 Paris<br>\s+France<br>\s+Tax ID: FR40303265045/');
    expect($html)->toMatch('/Bank Details<\/div>\s*<div class="notes-text">IBAN FR76 3000 6000 0112 3456 7890 189\nBIC AGRIFRPP<\/div>/');
    expect($html)->toContain('<div class="footer-text">Late payment: 40 EUR fixed fee and 3x the legal interest rate.</div>');
    expect(strpos($html, 'class="footer-text"'))->toBeLessThan(strpos($html, 'Acme Studio &middot; INV-2026-001'));
});

test('empty fields print nothing', function (?string $legal, ?string $zip, ?string $city, ?string $tax, string $name, array $lines, bool $taxShown) {
    $this->acme->forceFill([
        'legal_name' => $legal,
        'zip' => $zip,
        'city' => $city,
        'tax_id' => $tax,
    ])->save();

    $organization = $this->acme->fresh();

    expect($organization->sellerName())->toBe($name)
        ->and($organization->sellerAddressLines())->toBe($lines);

    $html = sellerPdfHtml($this->invoice->fresh());

    expect(str_contains($html, 'Tax ID:'))->toBe($taxShown);
    expect(str_contains($html, 'class="seller-details"'))->toBe($lines !== [] || $taxShown);
})->with([
    'nothing' => [null, null, null, null, 'Acme Studio', [], false],
    'zip only' => ['Acme Studio SARL', '75002', null, null, 'Acme Studio SARL', ['75002'], false],
    'city and tax id' => [null, null, 'Paris', 'FR40303265045', 'Acme Studio', ['Paris'], true],
    'empty strings' => ['', '75002', 'Paris', '', 'Acme Studio', ['75002 Paris'], false],
]);

test('a printable logo is embedded', function (string $extension, string $mime, int $images) {
    $path = "organization-logos/01JLOGO000000000000000000.{$extension}";
    sellerPdfPutLogo($this->acme, $path, UploadedFile::fake()->image("logo.{$extension}", 400, 100)->getContent());

    expect(OrganizationLogo::dataUri($this->acme->fresh()))->toStartWith("data:{$mime};base64,");

    expect(sellerPdfHtml($this->invoice->fresh()))->toContain('<img class="org-logo" src="data:'.$mime.';base64,');

    $response = $this->get(route('invoices.pdf', $this->invoice));

    $response->assertOk();
    expect(sellerPdfImageCount($response->getContent()))->toBe($images)
        ->and(str_contains($response->getContent(), '/SMask'))->toBe($images === 2);
})->with([
    'png' => ['png', 'image/png', 1],
    'jpg' => ['jpg', 'image/jpeg', 1],
    'webp (dompdf re-encodes it as PNG with a soft mask: image + mask)' => ['webp', 'image/webp', 2],
]);

test('a logo of exactly 2000 x 2000 pixels is printed and 2001 x 2000 is not', function () {
    sellerPdfPutLogo($this->acme, 'organization-logos/edge.png', sellerPdfPng(2000, 2000));

    expect(OrganizationLogo::dataUri($this->acme->fresh()))->not->toBeNull();

    sellerPdfPutLogo($this->acme, 'organization-logos/big.png', sellerPdfPng(2001, 2000));

    expect(OrganizationLogo::dataUri($this->acme->fresh()))->toBeNull();
});

test('an unprintable logo is left out and the PDF still downloads', function (?string $path, ?string $content) {
    if ($path !== null && $content !== null) {
        Storage::disk('local')->put($path, $content);
    }

    $this->acme->forceFill(['logo_path' => $path])->save();

    expect(OrganizationLogo::dataUri($this->acme->fresh()))->toBeNull();

    $response = $this->get(route('invoices.pdf', $this->invoice));

    $response->assertOk();
    expect(sellerPdfImageCount($response->getContent()))->toBe(0);
})->with([
    'file missing' => ['organization-logos/gone.png', null],
    'svg' => ['organization-logos/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'],
    'not an image' => ['organization-logos/logo.png', '<?php echo 1;'],
    'corrupt png' => ['organization-logos/logo.png', substr(sellerPdfPng(40, 40), 0, 20)],
    'too many pixels' => ['organization-logos/big.png', sellerPdfPng(2001, 2000)],
    'bmp is a real image of a type that is not printed' => ['organization-logos/logo.png', sellerPdfBmp()],
    'null' => [null, null],
    'empty file' => ['organization-logos/empty.png', ''],
]);

test('a disk that throws while reading the logo is reported and the PDF still downloads', function () {
    Exceptions::fake();

    $this->acme->forceFill(['logo_path' => 'organization-logos/logo.png'])->save();

    $disk = Mockery::mock();
    $disk->shouldReceive('get')->andThrow(new RuntimeException('disk down'));
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);

    expect(OrganizationLogo::dataUri($this->acme->fresh()))->toBeNull();

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'disk down');

    $this->get(route('invoices.pdf', $this->invoice))->assertOk()->assertHeader('content-type', 'application/pdf');
});
