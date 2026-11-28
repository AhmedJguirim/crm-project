<?php

use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

beforeEach(function () {
    Repeater::fake();

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'created_by' => $this->user->id,
    ]);
});

test('the invoice form refuses an amount above the column size', function () {
    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'contact_id' => $this->contact->id,
            'deal_id' => $this->deal->id,
            'lines' => [invoiceLineState(unitPrice: '100000000')],
            'issued_at' => today()->format('Y-m-d'),
            'due_at' => today()->addDays(30)->format('Y-m-d'),
        ])
        ->call('create')
        ->assertHasFormErrors(['lines.0.unit_price' => 'max']);

    expect(Invoice::query()->count())->toBe(0);
});

test('the invoice form accepts the largest amount the column holds', function () {
    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'contact_id' => $this->contact->id,
            'deal_id' => $this->deal->id,
            'lines' => [invoiceLineState(unitPrice: '99999999.99')],
            'issued_at' => today()->format('Y-m-d'),
            'due_at' => today()->addDays(30)->format('Y-m-d'),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Invoice::query()->firstOrFail()->amount)->toBe('99999999.99');
});

test('the payment modal limits the amount too', function () {
    $invoice = Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'amount' => 1000,
        'amount_paid' => 0,
        'status' => InvoiceStatus::Sent,
    ]);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->callAction('recordPayment', data: ['amount' => 100000000, 'paid_on' => today()->toDateString()])
        ->assertHasActionErrors(['amount' => 'max']);

    expect($invoice->refresh()->amount_paid)->toBe('0.00')
        ->and(InvoicePayment::query()->count())->toBe(0);
});
