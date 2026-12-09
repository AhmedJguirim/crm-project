<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/*
 * REF-58: the form fields an invoice and a quote share.
 */

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->org->update(['currency' => Currency::Gbp]);
    $this->actingAs($this->user);
    Filament::setTenant($this->org);
});

it('accepts a quote and keeps its own currency in the currency options', function () {
    $quote = Quote::factory()->create(['organization_id' => $this->org->id, 'currency' => Currency::Cad]);

    expect(BillingDocumentFields::currencyOptions($quote))->toBe([
        'TND' => 'Tunisian dinar (TND)',
        'EUR' => 'Euro (EUR)',
        'USD' => 'US dollar (USD)',
        'GBP' => 'British pound (GBP)',
        'CAD' => 'Canadian dollar (CAD)',
    ]);
});

it('lists only TND, EUR, USD and the home currency for a new document', function () {
    expect(array_keys(BillingDocumentFields::currencyOptions(null)))->toBe(['TND', 'EUR', 'USD', 'GBP'])
        ->and(BillingDocumentFields::homeCurrencyCode())->toBe('GBP');
});

it('words the lines repeater limits for an invoice and for a quote', function () {
    $invoice = BillingDocumentFields::linesRepeater('invoice', fn (): ?string => null);
    $quote = BillingDocumentFields::linesRepeater('quote', fn (): ?string => null);

    expect($invoice->getMinItems())->toBe(1)
        ->and($invoice->getMaxItems())->toBe(100)
        ->and($quote->getMaxItems())->toBe(100)
        ->and($invoice->getValidationMessages())->toMatchArray([
            'min' => 'An invoice needs at least one line.',
            'max' => 'An invoice can have at most 100 lines.',
        ])
        ->and($quote->getValidationMessages())->toMatchArray([
            'min' => 'A quote needs at least one line.',
            'max' => 'A quote can have at most 100 lines.',
        ]);
});

it('shows the stored totals of an invoice whose lines are locked', function () {
    Repeater::fake();

    $invoice = Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'status' => InvoiceStatus::Sent,
        'currency' => Currency::Gbp,
        'amount' => '120.00',
        'tax_total' => '20.00',
        'amount_paid' => 0,
    ]);

    $form = Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])->instance()->getSchema('form');

    expect($form->getComponent('lines_subtotal')->getState())->toBe('£100.00')
        ->and($form->getComponent('lines_tax')->getState())->toBe('£20.00')
        ->and($form->getComponent('lines_total')->getState())->toBe('£120.00');
});
