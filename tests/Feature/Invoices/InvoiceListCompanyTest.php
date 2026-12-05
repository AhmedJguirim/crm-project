<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * FEAT-206: the invoices list shows and filters the billed company.
 */

function listedInvoice(Organization $org, string $number, array $state = []): Invoice
{
    return Invoice::factory()->create(array_merge([
        'organization_id' => $org->id,
        'invoice_number' => $number,
        'status' => InvoiceStatus::Draft,
        'contact_id' => null,
        'company_id' => null,
    ], $state));
}

beforeEach(function () {
    $this->olive = User::factory()->onboardingCompleted()->create(['name' => 'Olive Owner']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme', 'created_by' => $this->olive->id]);
    $this->acme->members()->attach($this->olive->id, ['role' => OrganizationRole::Owner->value]);
    $this->actingAs($this->olive);
    Filament::setTenant($this->acme);

    $this->globex = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA']);
    $this->initech = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoe Martin']);
    $this->ann = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ann Lee']);

    $this->inv1 = listedInvoice($this->acme, 'INV-2026-001', ['company_id' => $this->globex->id, 'contact_id' => $this->zoe->id]);
    $this->inv2 = listedInvoice($this->acme, 'INV-2026-002', ['company_id' => $this->globex->id]);
    $this->inv3 = listedInvoice($this->acme, 'INV-2026-003', ['company_id' => $this->initech->id]);
    $this->inv4 = listedInvoice($this->acme, 'INV-2026-004', ['contact_id' => $this->ann->id]);
});

test('the Company column shows the billed company and links to it', function () {
    Livewire::test(ListInvoices::class)
        ->assertSuccessful()
        ->assertTableColumnFormattedStateSet('company.name', 'Globex SA', $this->inv1)
        ->assertTableColumnFormattedStateSet('company.name', null, $this->inv4)
        ->assertTableColumnFormattedStateSet('contact.name', null, $this->inv2)
        ->assertSeeHtml(e(CompanyResource::getUrl('edit', ['record' => $this->globex])));

    $page = Livewire::test(ListInvoices::class);

    expect($page->instance()->getTable()->getColumn('company.name')->getPlaceholder())->toBe('—');
    expect($page->instance()->getTable()->getColumn('contact.name')->getPlaceholder())->toBe('—');
});

test('a deleted billed company is still shown, marked, and not offered in the filter', function () {
    $this->initech->delete();

    $page = Livewire::test(ListInvoices::class)
        ->assertTableColumnFormattedStateSet('company.name', 'Initech (deleted)', $this->inv3)
        ->assertSeeHtml(e(CompanyResource::getUrl('edit', ['record' => $this->initech])));

    $field = $page->instance()->getTableFiltersForm()->getFlatFields(withHidden: true)['company_id.value'] ?? null;

    expect($field)->toBeInstanceOf(Select::class);
    expect($field->getOptions())->toHaveKey($this->globex->id)->not->toHaveKey($this->initech->id);
});

test('filtering by company', function () {
    Livewire::test(ListInvoices::class)
        ->filterTable('company_id', $this->globex->id)
        ->assertCanSeeTableRecords([$this->inv1, $this->inv2])
        ->assertCanNotSeeTableRecords([$this->inv3, $this->inv4])
        ->assertSee('Company: Globex SA');
});

test('the company filter set from a link', function () {
    Livewire::withQueryParams(['filters' => ['company_id' => ['value' => (string) $this->globex->id]]])
        ->test(ListInvoices::class)
        ->assertSet('tableFilters.company_id.value', (string) $this->globex->id)
        ->assertCanSeeTableRecords([$this->inv1, $this->inv2])
        ->assertCanNotSeeTableRecords([$this->inv3, $this->inv4]);
});

test('searching the table by company name', function () {
    Livewire::test(ListInvoices::class)
        ->searchTable('Initech')
        ->assertCanSeeTableRecords([$this->inv3])
        ->assertCanNotSeeTableRecords([$this->inv1, $this->inv2, $this->inv4]);
});

test('every role sees the column and can use the filter', function (OrganizationRole $role) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($user->id, ['role' => $role->value]);
    $this->actingAs($user);
    Filament::setTenant($this->acme);

    Livewire::test(ListInvoices::class)
        ->assertSuccessful()
        ->assertTableColumnFormattedStateSet('company.name', 'Globex SA', $this->inv1)
        ->filterTable('company_id', $this->globex->id)
        ->assertCanSeeTableRecords([$this->inv1, $this->inv2])
        ->assertCanNotSeeTableRecords([$this->inv3, $this->inv4]);
})->with([OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Member, OrganizationRole::Viewer]);

test('the list does not query the companies once per invoice', function () {
    $count = function (int $invoices): int {
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (preg_match('/from "companies"/i', $query->sql)) {
                $queries++;
            }
        });

        for ($i = 0; $i < $invoices; $i++) {
            $company = Company::factory()->create(['organization_id' => $this->acme->id]);
            listedInvoice($this->acme, sprintf('INV-NPLUS-%d-%d', $invoices, $i), ['company_id' => $company->id]);
        }

        $queries = 0;
        Livewire::test(ListInvoices::class)->assertSuccessful();

        return $queries;
    };

    $few = $count(2);
    $many = $count(8);

    expect($many)->toBe($few);
});
