<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * FEAT-169: the VAT exempt note is locked on issued invoices, never leaks across organizations, is printed as text
 * and a forged array is a validation error.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-03-10 12:00:00');

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->mia = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'mia@example.com']);

    $this->acme = Organization::factory()->timezone('UTC')->create([
        'name' => 'Acme Studio',
        'created_by' => $this->olga->id,
        'tax_exempt_note' => 'TVA non applicable, art. 293 B du CGI',
    ]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);
    $this->globex = Organization::factory()->create(['name' => 'Globex', 'created_by' => $this->olga->id]);
    $this->globex->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->acme->id]);
    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->abuseInvoice = function (InvoiceStatus $status, ?string $note): Invoice {
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->acme->id,
            'contact_id' => $this->contact->id,
            'status' => InvoiceStatus::Draft,
            'amount' => '100.00',
            'amount_paid' => 0,
            'paid_at' => null,
            'due_at' => '2026-03-20',
            'created_by' => $this->olga->id,
            'tax_exempt_note' => $note,
        ]);
        app(InvoiceLines::class)->replace($invoice, [invoiceLineState('Audit', '1', '100.00', '0')]);
        $invoice->forceFill(['status' => $status])->save();

        return $invoice->refresh();
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

test('a member forging the note of a Sent invoice changes nothing', function () {
    $invoice = ($this->abuseInvoice)(InvoiceStatus::Sent, 'TVA non applicable, art. 293 B du CGI');

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->set('data.tax_exempt_note', 'Forged mention')
        ->call('save')
        ->assertSuccessful()
        ->assertHasNoFormErrors();

    expect($invoice->fresh()->tax_exempt_note)->toBe('TVA non applicable, art. 293 B du CGI');
});

test('the default of another organization never prefills', function () {
    Filament::setTenant($this->globex);

    Livewire::test(CreateInvoice::class)->assertFormSet(['tax_exempt_note' => null]);
});

test('markup in the note is printed as text on the PDF and the View page', function () {
    $payload = '<script>alert(1)</script><b>Exempt</b>';
    $invoice = ($this->abuseInvoice)(InvoiceStatus::Draft, $payload);

    $html = view('pdf.invoice', [
        'invoice' => Invoice::query()->findOrFail($invoice->id)->load(['contact', 'deal.pipelineStage', 'organization', 'lines']),
        'organization' => $this->acme,
        'logoDataUri' => null,
    ])->render();

    expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;&lt;b&gt;Exempt&lt;/b&gt;')->not->toContain('<script>alert(1)');

    $view = Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])->assertSuccessful()->html();

    expect($view)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')->not->toContain('<script>alert(1)</script>');
});

test('a forged array on Organization Settings is a validation error and writes nothing', function () {
    $page = Livewire::test(EditOrganization::class)
        ->set('data.tax_exempt_note', ['x', 'y'])
        ->call('save');

    expect($page->errors()->get('data.tax_exempt_note'))->toBe(['The default VAT exempt note field must be a single value.'])
        ->and($this->acme->fresh()->tax_exempt_note)->toBe('TVA non applicable, art. 293 B du CGI');
});

test('a forged array on a Draft invoice is a validation error and writes nothing', function () {
    $invoice = ($this->abuseInvoice)(InvoiceStatus::Draft, 'TVA non applicable, art. 293 B du CGI');

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->set('data.tax_exempt_note', ['x', 'y'])
        ->call('save');

    expect($page->errors()->get('data.tax_exempt_note'))->toBe(['The VAT exempt note field must be a single value.'])
        ->and($invoice->fresh()->tax_exempt_note)->toBe('TVA non applicable, art. 293 B du CGI');
});
