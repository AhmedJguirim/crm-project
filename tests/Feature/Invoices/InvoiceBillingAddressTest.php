<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Address;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Support\OrganizationLogo;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/*
 * FEAT-204: the billed company's address is read live while the invoice is a Draft and copied onto it when it leaves Draft.
 */

function billingAddressPdfHtml(Invoice $invoice): string
{
    $organization = $invoice->organization()->first();

    return view('pdf.invoice', [
        'invoice' => $invoice->load(['contact', 'company.address', 'deal.pipelineStage', 'organization']),
        'organization' => $organization,
        'logoDataUri' => OrganizationLogo::dataUri($organization),
    ])->render();
}

function billingColumns(Invoice $invoice): array
{
    $fresh = Invoice::withoutGlobalScopes()->findOrFail($invoice->id);

    return [$fresh->billing_street, $fresh->billing_zip, $fresh->billing_city, $fresh->billing_country];
}

beforeEach(function () {
    Repeater::fake();

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->address = Address::factory()->create([
        'organization_id' => $this->acme->id,
        'street' => '12 Rue de Marseille',
        'zip' => '1000',
        'city' => 'Tunis',
        'country' => 'Tunisia',
    ]);
    $this->globex = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA', 'address_id' => $this->address->id]);

    $this->numbers = 0;
    $this->draftFor = fn (?Company $company, ?Contact $contact = null): Invoice => Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'company_id' => $company?->id,
        'contact_id' => $contact?->id,
        'created_by' => $this->olga->id,
        'invoice_number' => 'INV-2026-'.str_pad((string) ++$this->numbers, 3, '0', STR_PAD_LEFT),
        'amount' => '100.00',
        'amount_paid' => 0,
        'paid_at' => null,
        'status' => InvoiceStatus::Draft,
    ]);
    $this->invoice = ($this->draftFor)($this->globex);

    $this->moveAddress = fn () => $this->address->update(['street' => '99 Avenue Habib Bourguiba', 'city' => 'Sfax']);
});

test('Mark as Sent copies the address', function () {
    Livewire::test(ViewInvoice::class, ['record' => $this->invoice->id])
        ->callAction('markAsSent');

    expect(billingColumns($this->invoice))->toBe(['12 Rue de Marseille', '1000', 'Tunis', 'Tunisia']);
});

test('the address changed after issue is not printed', function () {
    $this->invoice->update(['status' => InvoiceStatus::Sent]);
    ($this->moveAddress)();

    $invoice = Invoice::findOrFail($this->invoice->id);

    expect($invoice->billingAddressLines())->toBe(['12 Rue de Marseille', '1000 Tunis', 'Tunisia']);

    $html = billingAddressPdfHtml($invoice);

    expect($html)->toContain('12 Rue de Marseille')->not->toContain('99 Avenue Habib Bourguiba');
});

test('a Draft reads the address live', function () {
    ($this->moveAddress)();

    expect(Invoice::findOrFail($this->invoice->id)->billingAddressLines())->toBe(['99 Avenue Habib Bourguiba', '1000 Sfax', 'Tunisia'])
        ->and(billingColumns($this->invoice))->toBe([null, null, null, null]);
});

test('a later save of an issued invoice keeps the copy', function () {
    $this->invoice->update(['status' => InvoiceStatus::Sent]);
    ($this->moveAddress)();

    $invoice = Invoice::findOrFail($this->invoice->id);
    $invoice->update(['notes' => 'Thanks']);
    $invoice->update(['status' => InvoiceStatus::Overdue]);

    expect(billingColumns($this->invoice)[0])->toBe('12 Rue de Marseille')
        ->and(Invoice::findOrFail($this->invoice->id)->notes)->toBe('Thanks');
});

test('back to Draft then issued again takes the new address', function () {
    $this->invoice->update(['status' => InvoiceStatus::Sent]);
    ($this->moveAddress)();

    $invoice = Invoice::findOrFail($this->invoice->id);
    $invoice->update(['status' => InvoiceStatus::Draft]);

    expect(billingColumns($invoice)[0])->toBe('12 Rue de Marseille');

    $invoice->update(['status' => InvoiceStatus::Sent]);

    expect(billingColumns($invoice))->toBe(['99 Avenue Habib Bourguiba', '1000', 'Sfax', 'Tunisia']);
});

test('issued again with no address by then nulls the copy', function () {
    $this->invoice->update(['status' => InvoiceStatus::Sent]);
    $invoice = Invoice::findOrFail($this->invoice->id);
    $invoice->update(['status' => InvoiceStatus::Draft]);
    $this->globex->update(['address_id' => null]);

    $invoice->update(['status' => InvoiceStatus::Sent]);

    expect(billingColumns($invoice))->toBe([null, null, null, null]);
});

test('issued with no address at all', function () {
    $initech = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $invoice = ($this->draftFor)($initech);

    $invoice->update(['status' => InvoiceStatus::Sent]);

    expect(billingColumns($invoice))->toBe([null, null, null, null])
        ->and(Invoice::findOrFail($invoice->id)->billingAddressLines())->toBe([]);
});

test('a partly filled address prints only what it has', function () {
    $partial = Address::factory()->create(['organization_id' => $this->acme->id, 'street' => '', 'zip' => '', 'city' => 'Tunis', 'country' => '']);
    $initech = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech', 'address_id' => $partial->id]);
    $invoice = ($this->draftFor)($initech);

    $invoice->update(['status' => InvoiceStatus::Sent]);

    expect(billingColumns($invoice))->toBe([null, null, 'Tunis', null])
        ->and(Invoice::findOrFail($invoice->id)->billingAddressLines())->toBe(['Tunis']);
});

test('a Draft cancelled directly also gets the copy', function () {
    $this->invoice->update(['status' => InvoiceStatus::Cancelled]);

    expect(billingColumns($this->invoice)[2])->toBe('Tunis');
});

test('a new invoice created already issued gets the copy', function () {
    $invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'company_id' => $this->globex->id,
        'invoice_number' => 'INV-2026-900',
        'status' => InvoiceStatus::Sent,
    ]);

    expect(billingColumns($invoice)[0])->toBe('12 Rue de Marseille');
});

test('a contact-only invoice gets nothing', function () {
    $zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin']);
    $invoice = ($this->draftFor)(null, $zoe);

    $invoice->update(['status' => InvoiceStatus::Sent]);

    expect(billingColumns($invoice))->toBe([null, null, null, null])
        ->and($invoice->billingAddressLines())->toBe([]);
});

test('issuing outside any tenant context still copies the address', function () {
    Filament::setTenant(null);

    $invoice = Invoice::withoutGlobalScopes()->findOrFail($this->invoice->id);
    $invoice->update(['status' => InvoiceStatus::Sent]);

    expect(billingColumns($invoice)[0])->toBe('12 Rue de Marseille');
});

test('a soft-deleted address is not copied', function () {
    $this->address->delete();

    $this->invoice->update(['status' => InvoiceStatus::Sent]);

    expect(billingColumns($this->invoice))->toBe([null, null, null, null]);
});

test('the address of a deleted company is still copied', function () {
    $this->globex->delete();

    $this->invoice->update(['status' => InvoiceStatus::Sent]);

    expect(billingColumns($this->invoice)[0])->toBe('12 Rue de Marseille');
});

test('an address of another organization is never copied', function () {
    $other = Organization::factory()->create(['name' => 'Other Org']);
    $foreign = Address::factory()->create(['organization_id' => $other->id, 'street' => 'Foreign Street 1', 'zip' => '9', 'city' => 'Elsewhere', 'country' => 'Nowhere']);
    Company::query()->withoutGlobalScopes()->whereKey($this->globex->id)->update(['address_id' => $foreign->id]);

    $this->invoice->update(['status' => InvoiceStatus::Sent]);

    expect(billingColumns($this->invoice))->toBe([null, null, null, null]);
});

test('a user forging the billing address through mass assignment', function () {
    $this->invoice->update(['status' => InvoiceStatus::Sent]);

    Invoice::findOrFail($this->invoice->id)->update(['billing_street' => 'Forged 1', 'notes' => 'x']);

    expect(billingColumns($this->invoice)[0])->toBe('12 Rue de Marseille')
        ->and(Invoice::findOrFail($this->invoice->id)->notes)->toBe('x');
});

test('a user forging the billing address in the edit form', function () {
    Livewire::test(EditInvoice::class, ['record' => $this->invoice->id])
        ->fillForm(['status' => InvoiceStatus::Sent])
        ->set('data.billing_street', 'Forged 2')
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = Invoice::findOrFail($this->invoice->id);

    expect($fresh->status)->toBe(InvoiceStatus::Sent)
        ->and(billingColumns($this->invoice)[0])->toBe('12 Rue de Marseille');
});

test('the View page shows the printed address', function () {
    $this->invoice->update(['status' => InvoiceStatus::Sent]);

    Livewire::test(ViewInvoice::class, ['record' => $this->invoice->id])
        ->assertSee('Billing address')
        ->assertSee('12 Rue de Marseille')
        ->assertSee('1000 Tunis')
        ->assertSee('Tunisia')
        ->assertSee('Saved when the invoice was issued.')
        ->assertDontSee('Read from the company until the invoice is issued.');
});

test('the View page of a Draft shows the live address and its hint', function () {
    Livewire::test(ViewInvoice::class, ['record' => $this->invoice->id])
        ->assertSee('Billing address')
        ->assertSee('12 Rue de Marseille')
        ->assertSee('Read from the company until the invoice is issued.');
});

test('the View page shows a placeholder for a company without address', function () {
    $initech = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $invoice = ($this->draftFor)($initech);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->assertSee('Billing address')
        ->assertSee('No address');
});

test('the View page of a contact-only invoice has no billing address', function () {
    $zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin']);
    $invoice = ($this->draftFor)(null, $zoe);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->assertDontSee('Billing address');
});

test('the View page escapes a hostile street', function () {
    $this->address->update(['street' => '<script>alert(1)</script>']);
    $this->invoice->update(['status' => InvoiceStatus::Sent]);

    Livewire::test(ViewInvoice::class, ['record' => $this->invoice->id])
        ->assertDontSee('<script>alert(1)</script>', false);
});

test('a company of another organization forced onto the invoice is never read', function () {
    $other = Organization::factory()->create(['name' => 'Other Org']);
    $foreignCompany = Company::factory()->create(['organization_id' => $other->id, 'name' => 'Umbrella', 'address_id' => $this->address->id]);
    Invoice::withoutGlobalScopes()->whereKey($this->invoice->id)->toBase()->update(['company_id' => $foreignCompany->id]);

    Invoice::findOrFail($this->invoice->id)->update(['status' => InvoiceStatus::Sent]);

    expect(billingColumns($this->invoice))->toBe([null, null, null, null]);
});
