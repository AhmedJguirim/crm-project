<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * FEAT-171: the default tax rate of an invoice (from Organization Settings, snapshot, followed by the lines still at it).
 */

const DEFAULT_RATE_MESSAGE = 'Enter a tax rate from 0 to 100 with at most 2 decimals.';

beforeEach(function () {
    Carbon::setTestNow('2026-03-10 12:00:00');

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->acme = Organization::factory()->timezone('UTC')->create([
        'name' => 'Acme Studio',
        'created_by' => $this->olga->id,
        'default_tax_rate' => '20.00',
    ]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Jane Roe']);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'created_by' => $this->olga->id,
        'title' => 'TechCorp Infra Expansion',
        'value' => '85000.00',
    ]);

    $this->makeDefaultRateInvoice = function (InvoiceStatus $status = InvoiceStatus::Draft, string $default = '20.00', string $lineRate = '20'): Invoice {
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->acme->id,
            'contact_id' => $this->contact->id,
            'status' => InvoiceStatus::Draft,
            'amount' => '100.00',
            'amount_paid' => 0,
            'paid_at' => null,
            'due_at' => '2026-03-20',
            'default_tax_rate' => $default,
        ]);
        app(InvoiceLines::class)->replace($invoice, [invoiceLineState('Audit', '1', '100.00', $lineRate)]);

        if ($status !== InvoiceStatus::Draft) {
            $invoice->forceFill(['status' => $status])->save();
        }

        return $invoice->refresh();
    };
    $this->lineKeys = fn (Testable $page): array => array_keys($page->get('data.lines'));
    $this->lineRate = fn (Testable $page, int $index): float => (float) $page->get('data.lines')[($this->lineKeys)($page)[$index]]['tax_rate'];
    $this->fillLine = function (Testable $page, int $index, string $description, string $quantity, string $unitPrice): Testable {
        $key = ($this->lineKeys)($page)[$index];

        return $page->set("data.lines.{$key}.description", $description)
            ->set("data.lines.{$key}.quantity", $quantity)
            ->set("data.lines.{$key}.unit_price", $unitPrice);
    };
    $this->addLine = fn (Testable $page): Testable => $page->callAction(TestAction::make('add')->schemaComponent('lines'));
});

afterEach(function () {
    Carbon::setTestNow();
});

test('a new invoice starts with the organization default, and so does its first line', function () {
    $page = Livewire::test(CreateInvoice::class);

    expect((float) $page->get('data.default_tax_rate'))->toBe(20.0)
        ->and(($this->lineRate)($page, 0))->toBe(20.0);
});

test('Add line uses the invoice default and a changed default moves only the lines still at the old one', function () {
    Repeater::fake();

    $page = Livewire::test(CreateInvoice::class)->fillForm(['contact_id' => $this->contact->id]);
    ($this->fillLine)($page, 0, 'Audit', '1', '100.00');

    ($this->addLine)($page);
    ($this->fillLine)($page, 1, 'Books', '2', '25.00');

    expect(($this->lineRate)($page, 1))->toBe(20.0);

    $page->set('data.lines.'.($this->lineKeys)($page)[1].'.tax_rate', '5.5')->set('data.default_tax_rate', '10');

    expect(($this->lineRate)($page, 0))->toBe(10.0)
        ->and(($this->lineRate)($page, 1))->toBe(5.5);

    ($this->addLine)($page);
    ($this->fillLine)($page, 2, 'Exempt fee', '1', '10.00');

    expect(($this->lineRate)($page, 2))->toBe(10.0);

    $page->call('create')->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->default_tax_rate)->toBe('10.00')
        ->and($invoice->amount)->toBe('173.75')
        ->and($invoice->tax_total)->toBe('13.75')
        ->and($invoice->lines()->orderBy('position')->get()->map(fn (InvoiceLine $line): array => [$line->tax_rate, $line->line_tax])->all())
        ->toBe([['10.00', '10.00'], ['5.50', '2.75'], ['10.00', '1.00']]);
});

test('a line at 0 stays at 0 when the default changes', function () {
    Repeater::fake();

    $page = Livewire::test(CreateInvoice::class);
    $page->set('data.lines.'.($this->lineKeys)($page)[0].'.tax_rate', '0')->set('data.default_tax_rate', '10');

    expect(($this->lineRate)($page, 0))->toBe(0.0);
});

test('a blank line rate counts as 0 when the default changes from 0', function () {
    Repeater::fake();

    $page = Livewire::test(CreateInvoice::class);
    $key = ($this->lineKeys)($page)[0];
    $page->set('data.default_tax_rate', '0')->set("data.lines.{$key}.tax_rate", '')->set('data.default_tax_rate', '10');

    expect(($this->lineRate)($page, 0))->toBe(10.0);
});

test('an invalid invoice default moves no line and is refused on save', function (string $value) {
    Repeater::fake();

    $page = Livewire::test(CreateInvoice::class)->fillForm(['contact_id' => $this->contact->id]);
    ($this->fillLine)($page, 0, 'Audit', '1', '100.00');

    $page->set('data.default_tax_rate', $value);

    expect(($this->lineRate)($page, 0))->toBe(20.0);

    $page->call('create');

    expect($page->errors()->get('data.default_tax_rate'))->toBe([DEFAULT_RATE_MESSAGE])
        ->and(Invoice::query()->count())->toBe(0);
})->with(['100.5', '-1', '7.255', '', 'abc', '1e1', ' 5']);

test('the deal prefill line gets the default', function () {
    Repeater::fake();

    Livewire::withQueryParams(['deal' => (string) $this->deal->id])->test(CreateInvoice::class)
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();
    $line = $invoice->lines()->sole();

    expect($line->tax_rate)->toBe('20.00')
        ->and($line->line_tax)->toBe('17000.00')
        ->and($invoice->amount)->toBe('102000.00')
        ->and($invoice->default_tax_rate)->toBe('20.00');
});

test('a blank line rate still counts as 0 even with a default', function () {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00', '')]])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->lines()->sole()->tax_rate)->toBe('0.00')
        ->and($invoice->amount)->toBe('100.00');
});

test('the organization default is a snapshot', function () {
    Repeater::fake();

    $invoice = ($this->makeDefaultRateInvoice)();
    $this->acme->update(['default_tax_rate' => '7.00']);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id]);
    ($this->addLine)($page);

    expect((float) $page->get('data.default_tax_rate'))->toBe(20.0)
        ->and(($this->lineRate)($page, 1))->toBe(20.0);
});

test('an existing invoice has default 0 on Edit', function () {
    Repeater::fake();

    $invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'status' => InvoiceStatus::Draft,
        'amount' => '100.00',
        'amount_paid' => 0,
        'paid_at' => null,
    ]);
    app(InvoiceLines::class)->replace($invoice, [invoiceLineState('Audit', '1', '100.00', '0')]);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id]);
    ($this->addLine)($page);

    expect(($this->lineRate)($page, 1))->toBe(0.0);
});

test('the default of a Draft can be changed on Edit and is stored', function () {
    Repeater::fake();

    $invoice = ($this->makeDefaultRateInvoice)();

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.default_tax_rate', '5.5')
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice->refresh();

    expect($invoice->default_tax_rate)->toBe('5.50')
        ->and($invoice->lines()->sole()->tax_rate)->toBe('5.50');
});

test('the default of a locked invoice is disabled', function (string $state, string $helper) {
    Repeater::fake();

    $invoice = ($this->makeDefaultRateInvoice)($state === 'sent' ? InvoiceStatus::Sent : InvoiceStatus::Draft);

    if ($state === 'payment') {
        InvoicePayment::factory()->create(['invoice_id' => $invoice->id, 'amount' => '10.00', 'paid_on' => '2026-03-09']);
    }

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->assertFormFieldDisabled('default_tax_rate')
        ->assertSee($helper);
})->with([
    'sent' => ['sent', "The lines can't change once the invoice is issued."],
    'payment' => ['payment', "The lines can't change once a payment is recorded."],
]);

test('a Draft shows the normal helper text and an enabled field', function () {
    Repeater::fake();

    $invoice = ($this->makeDefaultRateInvoice)();

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->assertFormFieldEnabled('default_tax_rate')
        ->assertSee('New lines start with this rate. Lines still at the previous default follow it.');
});
