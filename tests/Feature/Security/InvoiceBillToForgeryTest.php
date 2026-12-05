<?php

use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/*
 * FEAT-201: a forged "Bill to" or contact is refused on the server, and nothing is written.
 */

const BILL_TO_COMPANY_MESSAGE = 'Pick a company from the list.';
const BILL_TO_BILLED_PARTY_MESSAGE = 'Pick a contact, or a company in "Bill to".';
const BILL_TO_PAIR_MESSAGE = 'This contact isn\'t linked to the selected company. Pick one of its contacts or clear "Bill to".';

beforeEach(function () {
    Repeater::fake();
    config(['app.debug' => true]);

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
    $this->noah = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Noah Brun']);
    $this->zoe->companies()->attach($this->globex);
    $this->liam->companies()->attach($this->globex);
    $this->noah->companies()->attach($this->initech);

    $this->invoiceFor = fn (?Company $company, Contact $contact, InvoiceStatus $status = InvoiceStatus::Draft): Invoice => Invoice::factory()->create([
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

test('a forged other organization company on create is refused', function () {
    $page = Livewire::test(CreateInvoice::class)
        ->set('data.contact_id', $this->zoe->id)
        ->set('data.company_id', $this->umbrella->id)
        ->set('data.lines', [invoiceLineState()])
        ->call('create');

    expect($page->errors()->get('data.company_id'))->toContain(BILL_TO_COMPANY_MESSAGE)
        ->and(Invoice::query()->count())->toBe(0);
});

test('a forged deleted company on create is refused', function () {
    $page = Livewire::test(CreateInvoice::class)
        ->set('data.contact_id', $this->ava->id)
        ->set('data.company_id', $this->oldCo->id)
        ->set('data.lines', [invoiceLineState()])
        ->call('create');

    expect($page->errors()->get('data.company_id'))->toContain(BILL_TO_COMPANY_MESSAGE)
        ->and(Invoice::query()->count())->toBe(0);
});

test('a forged other organization company on a draft edit is refused', function () {
    $invoice = ($this->invoiceFor)(null, $this->ava);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.company_id', $this->umbrella->id)
        ->call('save');

    expect($page->errors()->get('data.company_id'))->toContain(BILL_TO_COMPANY_MESSAGE)
        ->and($invoice->fresh()->company_id)->toBeNull();
});

test('a forged contact who is not linked to the company is refused', function () {
    $page = Livewire::test(CreateInvoice::class)
        ->set('data.company_id', $this->globex->id)
        ->set('data.contact_id', $this->ava->id)
        ->set('data.lines', [invoiceLineState()])
        ->call('create');

    expect($page->errors()->get('data.contact_id'))->toContain(BILL_TO_PAIR_MESSAGE)
        ->and(Invoice::query()->count())->toBe(0);
});

test('a draft keeps its stored contact only with its stored company', function () {
    $invoice = ($this->invoiceFor)($this->globex, $this->zoe);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.company_id', $this->initech->id)
        ->set('data.contact_id', $this->zoe->id)
        ->call('save');

    expect($page->errors()->get('data.contact_id'))->toContain(BILL_TO_PAIR_MESSAGE)
        ->and($invoice->fresh())->company_id->toBe($this->globex->id)->contact_id->toBe($this->zoe->id);
});

test('the browser company of an issued invoice is ignored', function () {
    $invoice = ($this->invoiceFor)($this->globex, $this->liam, InvoiceStatus::Sent);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.company_id', $this->initech->id)
        ->call('save');

    expect($invoice->fresh()->company_id)->toBe($this->globex->id);
});

test('forging the company of an issued invoice does not let an unlinked contact pass', function () {
    $invoice = ($this->invoiceFor)($this->globex, $this->zoe, InvoiceStatus::Sent);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.company_id', $this->initech->id)
        ->set('data.contact_id', $this->noah->id)
        ->call('save');

    expect($page->errors()->get('data.contact_id'))->toContain(BILL_TO_PAIR_MESSAGE)
        ->and($invoice->fresh())->contact_id->toBe($this->zoe->id)->company_id->toBe($this->globex->id);
});

test('a forged contact on an issued invoice is refused when not linked to the stored company', function () {
    $invoice = ($this->invoiceFor)($this->globex, $this->zoe, InvoiceStatus::Sent);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.contact_id', $this->ava->id)
        ->call('save');

    expect($page->errors()->get('data.contact_id'))->toContain(BILL_TO_PAIR_MESSAGE)
        ->and($invoice->fresh()->contact_id)->toBe($this->zoe->id);
});

test('junk ids as the company never reach a query', function (mixed $junk) {
    $page = Livewire::test(CreateInvoice::class)
        ->set('data.contact_id', $this->ava->id)
        ->set('data.company_id', $junk)
        ->set('data.lines', [invoiceLineState()])
        ->call('create');

    expect($page->errors()->has('data.company_id'))->toBeTrue()
        ->and(Invoice::query()->count())->toBe(0);
})->with(['text' => 'abc', 'padded' => ' 5', 'overflow' => '9223372036854775808', 'negative' => '-1']);

test('forging a company on a Sent contact-only invoice does not make the contact optional', function () {
    $invoice = ($this->invoiceFor)(null, $this->zoe, InvoiceStatus::Sent);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.company_id', $this->globex->id)
        ->set('data.contact_id', null)
        ->call('save');

    expect($page->errors()->get('data.contact_id'))->toContain(BILL_TO_BILLED_PARTY_MESSAGE)
        ->and($invoice->fresh())->company_id->toBeNull()->contact_id->toBe($this->zoe->id);
});

test('a forged company with no contact on create is a form error, never a 500', function (string $company) {
    $page = Livewire::test(CreateInvoice::class)
        ->set('data.contact_id', null)
        ->set('data.company_id', $this->{$company}->id)
        ->set('data.lines', [invoiceLineState()])
        ->call('create');

    expect($page->errors()->get('data.company_id'))->toContain(BILL_TO_COMPANY_MESSAGE)
        ->and(Invoice::query()->count())->toBe(0);
})->with(['other organization' => 'umbrella', 'deleted' => 'oldCo']);
