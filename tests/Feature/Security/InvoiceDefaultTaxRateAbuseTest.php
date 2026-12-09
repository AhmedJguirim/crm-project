<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * FEAT-171: the default tax rate of an invoice and of an organization never trusts the browser.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-03-10 12:00:00');

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->mia = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id, 'default_tax_rate' => '20.00']);
    $this->globex = Organization::factory()->timezone('UTC')->create(['name' => 'Globex', 'created_by' => $this->olga->id, 'default_tax_rate' => '0.00']);
    foreach ([$this->acme, $this->globex] as $organization) {
        $organization->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    }
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Jane Roe']);
    $this->makeAbuseInvoice = function (InvoiceStatus $status = InvoiceStatus::Draft): Invoice {
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->acme->id,
            'contact_id' => $this->contact->id,
            'status' => InvoiceStatus::Draft,
            'amount' => '100.00',
            'amount_paid' => 0,
            'paid_at' => null,
            'due_at' => '2026-03-20',
            'default_tax_rate' => '20.00',
            'created_by' => $this->olga->id,
        ]);
        app(InvoiceLines::class)->replace($invoice, [invoiceLineState('Audit', '1', '100.00', '20')]);

        if ($status !== InvoiceStatus::Draft) {
            $invoice->forceFill(['status' => $status])->save();
        }

        return $invoice->refresh();
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

test('a member forging the default of a Sent invoice changes nothing', function () {
    Repeater::fake();

    $invoice = ($this->makeAbuseInvoice)(InvoiceStatus::Sent);
    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.default_tax_rate', '0')
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice->refresh();

    expect($invoice->default_tax_rate)->toBe('20.00')
        ->and($invoice->lines()->sole()->tax_rate)->toBe('20.00')
        ->and($invoice->amount)->toBe('120.00')
        ->and($invoice->tax_total)->toBe('20.00');
});

test('the default of another organization never prefills', function () {
    Filament::setTenant($this->globex);

    $page = Livewire::test(CreateInvoice::class);
    $key = array_key_first($page->get('data.lines'));

    expect((float) $page->get('data.default_tax_rate'))->toBe(0.0)
        ->and((float) $page->get("data.lines.{$key}.tax_rate"))->toBe(0.0);
});

test('a forged out-of-range default set straight into the state is refused', function () {
    Repeater::fake();

    $page = Livewire::test(CreateInvoice::class)->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00', '20')]]);
    $page->set('data.default_tax_rate', '250')->call('create');

    expect($page->errors()->get('data.default_tax_rate'))->toBe([BillingDocumentFields::TAX_RATE_MESSAGE])
        ->and(Invoice::query()->count())->toBe(0);
});

test('a forged array default is a validation error, never a 500', function (string $page) {
    Repeater::fake();

    $invoice = $page === 'edit' ? ($this->makeAbuseInvoice)() : null;

    $component = match ($page) {
        'create' => Livewire::test(CreateInvoice::class)->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00', '20')]]),
        'edit' => Livewire::test(EditInvoice::class, ['record' => $invoice->id]),
        'organization' => Livewire::test(EditOrganization::class),
    };

    $component->set('data.default_tax_rate', ['20', '5']);

    if ($page !== 'organization') {
        expect(array_values(array_map(fn (array $line) => (float) $line['tax_rate'], $component->get('data.lines')))[0])->toBe(20.0);
    }

    $component->call($page === 'create' ? 'create' : 'save')->assertHasFormErrors(['default_tax_rate']);

    expect(Invoice::query()->count())->toBe($page === 'edit' ? 1 : 0)
        ->and($this->acme->fresh()->default_tax_rate)->toBe('20.00');

    if ($invoice !== null) {
        expect($invoice->fresh()->default_tax_rate)->toBe('20.00');
    }
})->with(['create' => 'create', 'edit' => 'edit', 'organization' => 'organization']);

test('the database refuses an out-of-range default written around the form', function (string $table, string $constraint) {
    $invoice = ($this->makeAbuseInvoice)();
    $model = $table === 'invoices' ? Invoice::query()->whereKey($invoice->id) : Organization::query()->whereKey($this->acme->id);

    expect(fn () => DB::transaction(fn () => $model->update(['default_tax_rate' => 101])))
        ->toThrow(QueryException::class, $constraint);
})->with([
    'invoices' => ['invoices', 'invoices_default_tax_rate_range_check'],
    'organizations' => ['organizations', 'organizations_default_tax_rate_range_check'],
]);
