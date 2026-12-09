<?php

use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * FEAT-201: the invoice form picks the company billed ("Bill to"), prefilled from the deal or the contact.
 */

function billToOptions(Testable $page, string $field): array
{
    return $page->instance()->getSchema('form')->getComponent($field)->getOptions();
}

beforeEach(function () {
    Repeater::fake();

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->globex = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex SA']);
    $this->initech = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech']);
    $this->oldCo = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Old Co']);
    $this->oldCo->delete();

    $other = Organization::factory()->create(['name' => 'Other Org']);
    $this->umbrella = Company::factory()->create(['organization_id' => $other->id, 'name' => 'Umbrella']);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Zoe Martin']);
    $this->liam = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Liam Chen']);
    $this->ava = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ava Stone']);
    $this->zoe->companies()->attach($this->globex);
    $this->liam->companies()->attach([$this->globex->id, $this->initech->id]);

    $this->rollout = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->liam->id,
        'company_id' => $this->initech->id,
        'created_by' => $this->user->id,
        'title' => 'Initech rollout',
        'value' => '1200.00',
    ]);
    $this->renewal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->zoe->id,
        'company_id' => $this->initech->id,
        'created_by' => $this->user->id,
        'title' => 'Zoe renewal',
        'value' => '800.00',
    ]);

    $this->openWith = fn (array $params): Testable => Livewire::withQueryParams($params)->test(CreateInvoice::class);

    $this->draft = fn (?Company $company, Contact $contact, InvoiceStatus $status = InvoiceStatus::Draft): Invoice => Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'company_id' => $company?->id,
        'contact_id' => $contact->id,
        'created_by' => $this->user->id,
        'status' => $status,
        'amount' => '100.00',
        'amount_paid' => 0,
        'paid_at' => null,
    ]);
});

describe('the query-string prefill sets the company', function () {
    test('a deal fills its company when the contact is linked to it', function () {
        ($this->openWith)(['deal' => (string) $this->rollout->id])
            ->assertFormSet(['company_id' => $this->initech->id, 'contact_id' => $this->liam->id, 'deal_id' => $this->rollout->id]);
    });

    test('a deal whose company the contact is not linked to falls back to the contact company', function () {
        ($this->openWith)(['deal' => (string) $this->renewal->id])
            ->assertFormSet(['company_id' => $this->globex->id, 'contact_id' => $this->zoe->id]);
    });

    test('a contact with one company fills it', function () {
        ($this->openWith)(['contact' => (string) $this->zoe->id])
            ->assertFormSet(['company_id' => $this->globex->id, 'contact_id' => $this->zoe->id]);
    });

    test('a contact with two companies or none leaves it empty', function (string $contact) {
        ($this->openWith)(['contact' => (string) $this->{$contact}->id])
            ->assertFormSet(['company_id' => null, 'contact_id' => $this->{$contact}->id]);
    })->with(['two companies' => 'liam', 'no company' => 'ava']);

    test('a deal whose company was deleted falls back to the contact only live company', function () {
        $this->zoe->companies()->attach($this->oldCo);
        $this->renewal->update(['company_id' => $this->oldCo->id]);
        $this->oldCo->delete();

        ($this->openWith)(['deal' => (string) $this->renewal->id])
            ->assertFormSet(['company_id' => $this->globex->id]);
    });
});

describe('the defaults while filling the form', function () {
    test('picking a contact fills an empty Bill to with its only company and clears the deal', function () {
        Livewire::test(CreateInvoice::class)
            ->set('data.deal_id', null)
            ->set('data.contact_id', $this->zoe->id)
            ->assertFormSet(['company_id' => $this->globex->id, 'deal_id' => null]);
    });

    test('a contact with two companies leaves Bill to empty, then the deal fills it', function () {
        Livewire::test(CreateInvoice::class)
            ->set('data.contact_id', $this->liam->id)
            ->assertFormSet(['company_id' => null])
            ->set('data.deal_id', $this->rollout->id)
            ->assertFormSet(['company_id' => $this->initech->id]);
    });

    test('a chosen Bill to is never overwritten by a contact or a deal', function () {
        Livewire::test(CreateInvoice::class)
            ->set('data.company_id', $this->initech->id)
            ->set('data.contact_id', $this->liam->id)
            ->set('data.deal_id', $this->rollout->id)
            ->assertFormSet(['company_id' => $this->initech->id, 'contact_id' => $this->liam->id]);
    });

    test('a deal never overwrites a chosen Bill to with its own company', function () {
        Livewire::test(CreateInvoice::class)
            ->set('data.company_id', $this->globex->id)
            ->set('data.contact_id', $this->liam->id)
            ->set('data.deal_id', $this->rollout->id)
            ->assertFormSet(['company_id' => $this->globex->id]);
    });

    test('changing Bill to clears a contact who is not linked to it, and keeps a linked one', function () {
        Livewire::test(CreateInvoice::class)
            ->set('data.company_id', $this->globex->id)
            ->set('data.contact_id', $this->zoe->id)
            ->set('data.deal_id', $this->renewal->id)
            ->set('data.company_id', $this->initech->id)
            ->assertFormSet(['contact_id' => null, 'deal_id' => null])
            ->set('data.company_id', $this->globex->id)
            ->set('data.contact_id', $this->liam->id)
            ->set('data.company_id', $this->initech->id)
            ->assertFormSet(['contact_id' => $this->liam->id]);
    });

    test('clearing Bill to keeps the contact', function () {
        Livewire::test(CreateInvoice::class)
            ->set('data.company_id', $this->globex->id)
            ->set('data.contact_id', $this->zoe->id)
            ->set('data.company_id', null)
            ->assertFormSet(['company_id' => null, 'contact_id' => $this->zoe->id]);
    });

    test('the default company is null without a contact', function () {
        expect(BillingDocumentFields::defaultCompanyId(null, $this->rollout))->toBeNull()
            ->and(BillingDocumentFields::defaultCompanyId($this->liam->id, $this->rollout))->toBe($this->initech->id)
            ->and(BillingDocumentFields::defaultCompanyId($this->liam->id))->toBeNull();
    });
});

describe('the options', function () {
    test('the contact list is limited to the company contacts', function () {
        $page = Livewire::test(CreateInvoice::class)->set('data.company_id', $this->globex->id);

        expect(array_values(billToOptions($page, 'contact_id')))->toEqualCanonicalizing(['Zoe Martin', 'Liam Chen']);

        $page->assertSee('Only the contacts of the selected company are listed.');

        $page->set('data.company_id', null);

        expect(array_values(billToOptions($page, 'contact_id')))->toContain('Ava Stone', 'Zoe Martin', 'Liam Chen');
        $page->assertDontSee('Only the contacts of the selected company are listed.');
    });

    test('the company list shows live companies of the organization only', function () {
        $page = Livewire::test(CreateInvoice::class);

        expect(array_values(billToOptions($page, 'company_id')))->toEqualCanonicalizing(['Globex SA', 'Initech']);
    });
});

describe('saving', function () {
    test('an invoice billed to a company stores both', function () {
        Livewire::test(CreateInvoice::class)
            ->fillForm(['company_id' => $this->globex->id, 'contact_id' => $this->zoe->id, 'lines' => [invoiceLineState('Audit', '1', '500.00')]])
            ->call('create')
            ->assertHasNoFormErrors();

        $invoice = Invoice::query()->sole();

        expect($invoice->company_id)->toBe($this->globex->id)
            ->and($invoice->contact_id)->toBe($this->zoe->id);
    });

    test('a contact-only invoice is created as before', function () {
        Livewire::test(CreateInvoice::class)
            ->fillForm(['company_id' => null, 'contact_id' => $this->ava->id, 'lines' => [invoiceLineState()]])
            ->call('create')
            ->assertHasNoFormErrors();

        $invoice = Invoice::query()->sole();

        expect($invoice->company_id)->toBeNull()
            ->and($invoice->contact_id)->toBe($this->ava->id);
    });

    test('a company-only invoice is created', function () {
        Livewire::test(CreateInvoice::class)
            ->fillForm(['company_id' => $this->globex->id, 'contact_id' => null, 'lines' => [invoiceLineState()]])
            ->call('create')
            ->assertHasNoFormErrors();

        $invoice = Invoice::query()->sole();

        expect($invoice->company_id)->toBe($this->globex->id)
            ->and($invoice->contact_id)->toBeNull();
    });

    test('neither a company nor a contact is refused with a message', function () {
        $page = Livewire::test(CreateInvoice::class)
            ->fillForm(['company_id' => null, 'contact_id' => null, 'lines' => [invoiceLineState()]])
            ->call('create');

        expect($page->errors()->get('data.contact_id'))->toBe(['Pick a contact, or a company in "Bill to".'])
            ->and(Invoice::query()->count())->toBe(0);
    });

    test('clearing the contact of a Sent invoice billed to a company is saved', function () {
        $invoice = ($this->draft)($this->globex, $this->zoe, InvoiceStatus::Sent);

        Livewire::test(EditInvoice::class, ['record' => $invoice->id])
            ->fillForm(['contact_id' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($invoice->fresh())->company_id->toBe($this->globex->id)->contact_id->toBeNull();
    });

    test('an old pair still saves after the contact left the company', function () {
        $invoice = ($this->draft)($this->globex, $this->zoe);
        $this->zoe->companies()->detach($this->globex);

        Livewire::test(EditInvoice::class, ['record' => $invoice->id])
            ->fillForm(['notes' => 'Updated'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($invoice->fresh()->notes)->toBe('Updated');
    });

    test('a deleted company stays on its invoice and shows as deleted', function () {
        $invoice = ($this->draft)($this->globex, $this->zoe);
        $this->globex->delete();

        $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id]);

        expect($page->instance()->getSchema('form')->getComponent('company_id')->getOptionLabel())->toBe('Globex SA (deleted)');

        $page->fillForm(['notes' => 'Kept'])->call('save')->assertHasNoFormErrors();

        expect($invoice->fresh())->notes->toBe('Kept')->company_id->toBe($this->globex->id);

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->assertSee('Globex SA (deleted)');
    });

    test('a draft invoice can change its company', function () {
        $invoice = ($this->draft)($this->globex, $this->liam);

        Livewire::test(EditInvoice::class, ['record' => $invoice->id])
            ->fillForm(['company_id' => $this->initech->id])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($invoice->fresh()->company_id)->toBe($this->initech->id);
    });

    test('Bill to is locked once the invoice is issued', function () {
        $invoice = ($this->draft)($this->globex, $this->zoe, InvoiceStatus::Sent);

        $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id]);
        $field = $page->instance()->getSchema('form')->getComponent('company_id');

        expect($field->isDisabled())->toBeTrue();

        $page->assertSee("The company billed can't change once the invoice is issued.");
    });
});

describe('the view page', function () {
    test('shows the company billed or a dash', function (string $contact, ?string $company, string $shown) {
        $invoice = ($this->draft)($company === null ? null : $this->{$company}, $this->{$contact});

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->assertSee('Bill to')
            ->assertSee($shown);
    })->with([
        'company' => ['zoe', 'globex', 'Globex SA'],
        'none' => ['ava', null, '—'],
    ]);

    test('the label is the name, with deleted marked and null without a company', function () {
        $invoice = ($this->draft)($this->globex, $this->zoe);

        expect($invoice->fresh()->companyLabel())->toBe('Globex SA')
            ->and(($this->draft)(null, $this->ava)->companyLabel())->toBeNull();

        $this->globex->delete();

        expect($invoice->fresh()->companyLabel())->toBe('Globex SA (deleted)');
    });
});
