<?php

use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-03-10 12:00:00');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('a forged tax rate in the create form never reaches the stored line', function () {
    Repeater::fake();

    $forged = [...invoiceLineState('Audit', '1', '100.00'), 'tax_rate' => '20'];

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [$forged]])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::query()->firstOrFail();
    $line = $invoice->lines()->firstOrFail();

    expect($invoice->amount)->toBe('100.00')
        ->and($invoice->tax_total)->toBe('0.00')
        ->and($line->tax_rate)->toBe('0.00')
        ->and($line->line_tax)->toBe('0.00');
});

test('a forged tax rate on the edit form of a draft is ignored', function () {
    Repeater::fake();

    $invoice = Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'status' => InvoiceStatus::Draft,
        'amount' => '100.00',
        'amount_paid' => 0,
        'paid_at' => null,
        'due_at' => '2026-03-20',
    ]);
    app(InvoiceLines::class)->replace($invoice, [invoiceLineState('Audit', '1', '100.00')]);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->fillForm(['lines' => [[...invoiceLineState('Audit', '1', '100.00'), 'tax_rate' => '20', 'line_tax' => '20.00']]])
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice->refresh();

    expect($invoice->amount)->toBe('100.00')
        ->and($invoice->tax_total)->toBe('0.00')
        ->and($invoice->lines()->first()->tax_rate)->toBe('0.00')
        ->and($invoice->lines()->first()->line_tax)->toBe('0.00');
});

test('a forged tax total in the form data is ignored', function () {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00')]])
        ->set('data.tax_total', '50.00')
        ->set('data.amount', '999.00')
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::query()->firstOrFail();

    expect($invoice->tax_total)->toBe('0.00')
        ->and($invoice->amount)->toBe('100.00');
});

test('the service input of the form keeps only the three line keys', function () {
    $lines = InvoiceForm::linesForService([
        [...invoiceLineState('A', '2', '10.00'), 'tax_rate' => '20', 'line_tax' => '9.99', 'organization_id' => 99, 'invoice_id' => 1],
        'not an array',
        ['description' => 'B', 'quantity' => 1, 'unit_price' => 2.5, 'tax_rate' => 20],
    ]);

    expect($lines)->toBe([
        ['description' => 'A', 'quantity' => '2', 'unit_price' => '10.00'],
        'not an array',
        ['description' => 'B', 'quantity' => '1', 'unit_price' => '2.5'],
    ])->and(InvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0);
});
