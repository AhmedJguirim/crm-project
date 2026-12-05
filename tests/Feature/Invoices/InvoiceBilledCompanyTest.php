<?php

use App\Enums\InvoiceStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * FEAT-200: an invoice can be billed to a company (FEAT-112, slice 1: schema, model, constraint).
 */

beforeEach(function () {
    $this->acme = Organization::factory()->create(['name' => 'Acme']);
    $this->globex = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA']);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoe Martin']);

    $this->other = Organization::factory()->create(['name' => 'Other Org']);
    $this->initech = Company::factory()->create(['organization_id' => $this->other->id, 'name' => 'Initech']);
});

test('an invoice billed to a company only is stored', function () {
    $invoice = Invoice::factory()->billedToCompany($this->globex)->create();

    app(TenantContext::class)->set($this->acme->id);

    $fresh = Invoice::findOrFail($invoice->id);

    expect($fresh->contact_id)->toBeNull()
        ->and($fresh->company_id)->toBe($this->globex->id)
        ->and($fresh->organization_id)->toBe($this->acme->id)
        ->and($fresh->company->name)->toBe('Globex SA')
        ->and($fresh->contact)->toBeNull()
        ->and($this->globex->invoices()->pluck('id')->all())->toBe([$invoice->id]);
});

test('an invoice with a company and a contact person stores both', function () {
    $invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'company_id' => $this->globex->id,
        'contact_id' => $this->zoe->id,
    ]);

    expect($invoice->fresh()->company_id)->toBe($this->globex->id)
        ->and($invoice->fresh()->contact_id)->toBe($this->zoe->id);
});

test('the factory state creates the contact person in the company organization when asked', function () {
    $invoice = Invoice::factory()->billedToCompany($this->globex, true)->create();

    app(TenantContext::class)->set($this->acme->id);

    expect(Invoice::findOrFail($invoice->id)->contact->organization_id)->toBe($this->acme->id);
});

test('the database refuses an invoice with neither a company nor a contact', function () {
    expect(fn () => DB::transaction(fn () => DB::table('invoices')->insert([
        'organization_id' => $this->acme->id,
        'contact_id' => null,
        'company_id' => null,
        'invoice_number' => 'INV-NONE-1',
        'amount' => 10,
        'currency' => 'USD',
        'issued_at' => today(),
        'due_at' => today(),
        'status' => InvoiceStatus::Draft->value,
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toThrow(QueryException::class, 'invoices_billed_party_check');

    expect(DB::table('invoices')->where('organization_id', $this->acme->id)->count())->toBe(0);
});

test('the database refuses to clear the last billed party of an invoice', function () {
    $invoice = Invoice::factory()->billedToCompany($this->globex)->create();

    expect(fn () => DB::transaction(fn () => DB::table('invoices')->where('id', $invoice->id)->update(['company_id' => null])))
        ->toThrow(QueryException::class, 'invoices_billed_party_check');

    expect($invoice->fresh()->company_id)->toBe($this->globex->id);
});

test('an existing contact-only invoice is unchanged', function () {
    $invoice = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'status' => InvoiceStatus::Draft]);

    $invoice->update(['status' => InvoiceStatus::Sent]);

    expect($invoice->fresh()->company_id)->toBeNull()
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Sent)
        ->and($invoice->fresh()->contact_id)->toBe($this->zoe->id);
});

test('a forged company of another organization is refused on create', function () {
    expect(fn () => Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'company_id' => $this->initech->id,
    ]))->toThrow(ModelNotFoundException::class);

    expect(Invoice::withoutGlobalScopes()->where('company_id', $this->initech->id)->count())->toBe(0);
});

test('a forged company of another organization is refused on update', function () {
    $invoice = Invoice::factory()->billedToCompany($this->globex)->create();

    expect(fn () => $invoice->update(['company_id' => $this->initech->id]))->toThrow(ModelNotFoundException::class);

    expect($invoice->fresh()->company_id)->toBe($this->globex->id)
        ->and(Invoice::withoutGlobalScopes()->where('company_id', $this->initech->id)->count())->toBe(0);
});

test('a forged company is refused when the organization comes from the tenant context', function () {
    $count = Invoice::withoutGlobalScopes()->count();

    expect(fn () => app(TenantContext::class)->run($this->acme->id, fn () => Invoice::create([
        'company_id' => $this->initech->id,
        'invoice_number' => 'INV-FORGED-1',
        'amount' => 10,
        'issued_at' => today(),
        'due_at' => today(),
    ])))->toThrow(ModelNotFoundException::class);

    expect(Invoice::withoutGlobalScopes()->count())->toBe($count);
});

test('a company that does not exist is refused', function () {
    expect(fn () => Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'company_id' => 999999999,
    ]))->toThrow(ModelNotFoundException::class);
});

test('a deleted company stays readable on its invoice', function () {
    $invoice = Invoice::factory()->billedToCompany($this->globex)->create();

    $this->globex->delete();

    app(TenantContext::class)->set($this->acme->id);

    $fresh = Invoice::findOrFail($invoice->id);
    $fresh->update(['notes' => 'Thanks']);

    expect($fresh->fresh()->company_id)->toBe($this->globex->id)
        ->and($fresh->fresh()->company->name)->toBe('Globex SA')
        ->and($fresh->fresh()->notes)->toBe('Thanks');
});

test('the organization is taken from the company when there is no tenant and no contact', function () {
    $invoice = Invoice::create([
        'company_id' => $this->globex->id,
        'invoice_number' => 'INV-CO-1',
        'amount' => 10,
        'issued_at' => today(),
        'due_at' => today(),
    ]);

    expect($invoice->fresh()->organization_id)->toBe($this->acme->id);
});

test('the invoice is kept when the company row is removed by the database outside a purge', function () {
    $invoice = Invoice::factory()->billedToCompany($this->globex)->create();

    expect(fn () => DB::transaction(fn () => DB::table('companies')->where('id', $this->globex->id)->delete()))
        ->toThrow(QueryException::class);

    expect(Invoice::withoutGlobalScopes()->whereKey($invoice->id)->exists())->toBeTrue();
});

test('an invoice can still be saved against a company deleted since, in the same organization', function () {
    $this->globex->delete();

    $invoice = Invoice::factory()->billedToCompany($this->globex)->create();

    expect($invoice->fresh()->company_id)->toBe($this->globex->id);
});
