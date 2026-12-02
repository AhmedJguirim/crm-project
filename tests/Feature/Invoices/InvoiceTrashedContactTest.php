<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Services\Invoices\InvoicePdf;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

/*
 * BUG-108: an invoice keeps working after its contact was deleted.
 */

function trashedContactPdfHtml(Invoice $invoice): string
{
    $invoice = Invoice::query()->findOrFail($invoice->id);

    return view('pdf.invoice', [
        'invoice' => $invoice->load(['contact', 'deal.pipelineStage', 'organization', 'lines']),
        'organization' => $invoice->organization,
        'logoDataUri' => null,
    ])->render();
}

beforeEach(function () {
    Repeater::fake();

    $this->olive = User::factory()->onboardingCompleted()->create(['name' => 'Olive Owner']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme', 'created_by' => $this->olive->id]);
    $this->acme->members()->attach($this->olive->id, ['role' => OrganizationRole::Owner->value]);
    $this->actingAs($this->olive);
    Filament::setTenant($this->acme);

    $this->zoe = Contact::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Zoé Martin',
        'email' => 'zoe@client.test',
        'phone' => '+33 6 12 34 56 78',
    ]);
    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'invoice_number' => 'INV-2026-001',
        'status' => InvoiceStatus::Draft,
        'amount' => '100.00',
    ]);
    $this->zoe->delete();
});

test('the invoice list opens for every role and shows the deleted contact', function (OrganizationRole $role) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($user->id, ['role' => $role->value]);
    $this->actingAs($user);
    Filament::setTenant($this->acme);

    Livewire::test(ListInvoices::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$this->invoice])
        ->assertSee('INV-2026-001')
        ->assertSee('Zoé Martin (deleted)')
        ->assertSeeHtml(e(ContactResource::getUrl('view', ['record' => $this->zoe])));
})->with([OrganizationRole::Owner, OrganizationRole::Viewer]);

test('searching the list by the deleted contact name finds the invoice', function () {
    Livewire::test(ListInvoices::class)
        ->searchTable('Zoé')
        ->assertCanSeeTableRecords([$this->invoice]);
});

test('the contact filter offers live contacts only and still filters', function () {
    $ana = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ana Live']);
    $other = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $ana->id,
        'invoice_number' => 'INV-2026-002',
        'status' => InvoiceStatus::Draft,
    ]);

    $page = Livewire::test(ListInvoices::class);
    $field = $page->instance()->getTableFiltersForm()->getFlatFields(withHidden: true)['contact_id.value'] ?? null;

    expect($field)->toBeInstanceOf(Select::class);
    expect($field->getOptions())->toHaveKey($ana->id)->not->toHaveKey($this->zoe->id);

    $page->filterTable('contact_id', $ana->id)
        ->assertCanSeeTableRecords([$other])
        ->assertCanNotSeeTableRecords([$this->invoice]);
});

test('the invoice view page shows the deleted contact', function () {
    Livewire::test(ViewInvoice::class, ['record' => $this->invoice->id])
        ->assertSuccessful()
        ->assertSee('Zoé Martin (deleted)');
});

test('the invoice pdf downloads and prints the contact as billed, without the deleted mark', function () {
    $this->get(route('invoices.pdf', $this->invoice))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $html = trashedContactPdfHtml($this->invoice);

    expect($html)->toContain('Zoé Martin')
        ->toContain('zoe@client.test')
        ->toContain('+33 6 12 34 56 78')
        ->not->toContain('(deleted)');

    expect(app(InvoicePdf::class)->make($this->invoice->fresh()))->not->toBeEmpty();
});

test('the edit page keeps the deleted contact and saves without changes', function () {
    Livewire::test(EditInvoice::class, ['record' => $this->invoice->id])
        ->assertFormSet(['contact_id' => $this->zoe->id])
        ->assertFormFieldExists('contact_id', fn (Select $field): bool => $field->getOptionLabel() === 'Zoé Martin (deleted)')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->invoice->fresh()->contact_id)->toBe($this->zoe->id);
});

test('the edit page does not offer other deleted contacts', function () {
    $ana = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ana Live']);
    $tom = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Tom Gone']);
    $tom->delete();

    Livewire::test(EditInvoice::class, ['record' => $this->invoice->id])
        ->assertFormFieldExists('contact_id', function (Select $field) use ($ana, $tom): bool {
            $options = $field->getOptions();

            return array_key_exists($this->zoe->id, $options)
                && array_key_exists($ana->id, $options)
                && ! array_key_exists($tom->id, $options);
        });
});

test('a forged other deleted contact on the edit page is refused', function () {
    $tom = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Tom Gone']);
    $tom->delete();

    Livewire::test(EditInvoice::class, ['record' => $this->invoice->id])
        ->fillForm(['contact_id' => $tom->id])
        ->call('save')
        ->assertHasFormErrors(['contact_id']);

    expect($this->invoice->fresh()->contact_id)->toBe($this->zoe->id);
});

test('a forged deleted contact on the create page is refused', function () {
    $count = Invoice::query()->count();

    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'contact_id' => $this->zoe->id,
            'lines' => [invoiceLineState(unitPrice: '100.00')],
            'issued_at' => today()->format('Y-m-d'),
            'due_at' => today()->addDays(30)->format('Y-m-d'),
        ])
        ->call('create')
        ->assertHasFormErrors(['contact_id']);

    expect(Invoice::query()->count())->toBe($count)
        ->and(Invoice::withoutGlobalScopes()->where('contact_id', $this->zoe->id)->count())->toBe(1);
});

test('a forged contact of another organization is refused on the edit page', function () {
    $globex = Organization::factory()->timezone('UTC')->create(['name' => 'Globex', 'created_by' => $this->olive->id]);
    $gus = Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Gus Live']);

    Livewire::test(EditInvoice::class, ['record' => $this->invoice->id])
        ->fillForm(['contact_id' => $gus->id])
        ->call('save')
        ->assertHasFormErrors(['contact_id']);

    expect($this->invoice->fresh()->contact_id)->toBe($this->zoe->id);
});

test("another organization's invoices stay invisible", function () {
    $globex = Organization::factory()->timezone('UTC')->create(['name' => 'Globex', 'created_by' => $this->olive->id]);
    $gus = Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Gus Other']);
    $foreign = Invoice::factory()->create([
        'organization_id' => $globex->id,
        'contact_id' => $gus->id,
        'invoice_number' => 'INV-GLX-001',
        'status' => InvoiceStatus::Draft,
    ]);
    $gus->delete();

    Livewire::test(ListInvoices::class)
        ->assertCanSeeTableRecords([$this->invoice])
        ->assertCanNotSeeTableRecords([$foreign])
        ->assertDontSee('INV-GLX-001')
        ->assertDontSee('Gus Other');

    expect($this->invoice->fresh()->contact->organization_id)->toBe($this->acme->id);
});

test('contactLabel is null without a contact and plain for a live one', function () {
    $live = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ana Live']);
    $invoice = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $live->id]);

    expect($invoice->contactLabel())->toBe('Ana Live')
        ->and($this->invoice->fresh()->contactLabel())->toBe('Zoé Martin (deleted)');

    expect($this->invoice->fresh()->setRelation('contact', null)->contactLabel())->toBeNull();
});
