<?php

use App\Actions\Organization\DeleteOrganization;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Models\User;
use App\Services\Quotes\QuoteLines;
use App\Services\Quotes\QuotePdf;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;

/*
 * FEAT-227: hostile use of the quote PDF download.
 */

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->makeQuote = function (array $lines, array $attributes = []): Quote {
        $quote = Quote::factory()->create([
            'organization_id' => $this->acme->id,
            'contact_id' => Contact::factory()->create(['organization_id' => $this->acme->id])->id,
            'company_id' => null,
            'deal_id' => null,
            'quote_number' => 'Q-2026-001',
            'status' => QuoteStatus::Draft,
            'amount' => '0.00',
            'issued_at' => '2026-12-09',
            'valid_until' => '2027-01-08',
            'created_by' => $this->olga->id,
            'notes' => null,
            ...$attributes,
        ]);

        app(QuoteLines::class)->replace($quote, $lines);

        return $quote->refresh();
    };

    $this->quote = ($this->makeQuote)([['description' => 'Discovery workshop', 'quantity' => '1', 'unit_price' => '10.00']]);
});

function quotePdfAbuseImageCount(string $content): int
{
    return substr_count($content, '/Subtype /Image');
}

test('a member of another organization forging the quote id gets 403 and nothing', function () {
    $gus = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'gus@example.com']);
    $other = Organization::factory()->create(['created_by' => $gus->id]);
    $other->members()->attach($gus->id, ['role' => OrganizationRole::Owner->value]);

    $response = $this->actingAs($gus)->get(route('quotes.pdf', $this->quote));

    $response->assertForbidden();
    expect($response->getContent())->not->toContain('Discovery workshop')->not->toContain('%PDF');
});

test('a removed member keeping the link gets 403', function () {
    $mia = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'mia@example.com']);
    $this->acme->members()->attach($mia->id, ['role' => OrganizationRole::Member->value]);

    $this->actingAs($mia)->get(route('quotes.pdf', $this->quote))->assertOk();

    $this->acme->members()->detach($mia->id);

    $this->actingAs($mia->fresh())->get(route('quotes.pdf', $this->quote))->assertForbidden();
});

test('the link of a deleted organization gives 403, never 500', function () {
    $mia = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'mia@example.com']);
    $this->acme->members()->attach($mia->id, ['role' => OrganizationRole::Member->value]);
    $stranger = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'gus@example.com']);

    expect(app(DeleteOrganization::class)->handle($this->olga, $this->acme))->toBeNull();

    foreach ([$mia, $stranger, $this->olga] as $user) {
        $this->actingAs($user->fresh())->get(route('quotes.pdf', $this->quote))->assertForbidden();
    }
});

test('the download needs no panel tenant: the quote is found outside the tenant scope and rendered inside its own context', function () {
    Filament::setTenant(null);

    $this->get(route('quotes.pdf', $this->quote))->assertOk()->assertHeader('content-type', 'application/pdf');
});

test('a guest is sent to the login', function () {
    auth()->logout();

    $this->get(route('quotes.pdf', $this->quote))->assertRedirect();
});

test('junk ids give 404', function (string $junk) {
    $this->get("/quotes/{$junk}/pdf")->assertNotFound();
})->with(['abc', '-1', '99999999999999999999', '999999', '1.5', '0x10']);

test('markup in user text is printed as text', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => '<b>Evil</b> SA']);
    $quote = ($this->makeQuote)(
        [['description' => '<img src="https://evil.test/x.png"> & <b>bold</b>', 'quantity' => '1', 'unit_price' => '10.00']],
        ['company_id' => $company->id, 'notes' => '<script>alert(1)</script>', 'quote_number' => 'Q-2026-009'],
    );

    $html = view('pdf.quote', QuotePdf::viewData(Quote::query()->findOrFail($quote->id)))->render();

    expect($html)->toContain('&lt;img src=&quot;https://evil.test/x.png&quot;&gt; &amp; &lt;b&gt;bold&lt;/b&gt;')
        ->toContain('&lt;script&gt;')->toContain('&lt;b&gt;Evil&lt;/b&gt; SA')
        ->not->toContain('<img src="https://evil.test')->not->toContain('<script>')->not->toContain('<b>bold</b>');

    $response = $this->get(route('quotes.pdf', $quote));

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(quotePdfAbuseImageCount($response->getContent()))->toBe(0)
        ->and(QuoteLine::query()->count())->toBe(2);
});

test('a 255-character description without spaces still downloads', function () {
    $quote = ($this->makeQuote)([['description' => str_repeat('W', 255), 'quantity' => '1', 'unit_price' => '10.00']], ['quote_number' => 'Q-2026-010']);

    $this->get(route('quotes.pdf', $quote))->assertOk()->assertHeader('content-type', 'application/pdf');
});

test('quote and invoice PDFs share one budget', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'UTC'));

    $invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->acme->id])->id,
    ]);

    foreach (range(1, 20) as $ignored) {
        $this->get(route('invoices.pdf', $invoice))->assertOk();
    }

    $this->get(route('quotes.pdf', $this->quote))
        ->assertStatus(429)
        ->assertSee('Too many PDF downloads in a short time. Please try again in 1 minute.')
        ->assertDontSee('%PDF', false);
});

test('the route wiring', function () {
    $middleware = array_values(array_filter(
        Route::getRoutes()->getByName('quotes.pdf')->gatherMiddleware(),
        fn (mixed $name): bool => is_string($name) && ($name === 'auth' || str_starts_with($name, 'throttle:')),
    ));

    expect($middleware)->toBe(['auth', 'throttle:invoice-pdf']);
});
