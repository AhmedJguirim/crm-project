<?php

use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\User;
use Filament\Facades\Filament;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);
});

test('contact resource is globally searchable by name email and phone', function () {
    expect(ContactResource::getGloballySearchableAttributes())
        ->toBe(['name', 'email', 'phone']);
});

test('deal resource is globally searchable by title and contact name', function () {
    expect(DealResource::getGloballySearchableAttributes())
        ->toBe(['title', 'contact.name']);
});

test('invoice resource is globally searchable by number and contact name', function () {
    expect(InvoiceResource::getGloballySearchableAttributes())
        ->toBe(['invoice_number', 'contact.name']);
});

test('quote resource is globally searchable by number and contact name', function () {
    expect(QuoteResource::getGloballySearchableAttributes())
        ->toBe(['quote_number', 'contact.name']);
});

test('task resource is globally searchable by title and contact name', function () {
    expect(TaskResource::getGloballySearchableAttributes())
        ->toBe(['title', 'contact.name']);
});

test('global search returns matching contacts', function () {
    $contact = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Unique Searchable Name',
    ]);

    $results = ContactResource::getGlobalSearchResults('Unique Searchable');

    expect($results->count())->toBeGreaterThanOrEqual(1);
});

test('global search returns matching deals', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $deal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $contact->id,
        'created_by' => $this->user->id,
        'title' => 'Unique Deal Title XYZ',
    ]);

    $results = DealResource::getGlobalSearchResults('Unique Deal Title XYZ');

    expect($results->count())->toBeGreaterThanOrEqual(1);
});

test('global search returns matching invoices', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $invoice = Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $contact->id,
        'invoice_number' => 'INV-SEARCH-001',
    ]);

    $results = InvoiceResource::getGlobalSearchResults('INV-SEARCH-001');

    expect($results->count())->toBeGreaterThanOrEqual(1);
});

test('global search returns my quote by number and by contact name, never another organization quote', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Quoted Searchable Person']);
    $mine = Quote::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $contact->id, 'quote_number' => 'Q-2026-001']);

    $other = Organization::factory()->create();
    $foreignContact = Contact::factory()->create(['organization_id' => $other->id, 'name' => 'Quoted Searchable Person']);
    Quote::factory()->create(['organization_id' => $other->id, 'contact_id' => $foreignContact->id, 'quote_number' => 'Q-2026-001']);

    foreach (['Q-2026-001', 'Quoted Searchable'] as $term) {
        $results = QuoteResource::getGlobalSearchResults($term);

        expect($results)->toHaveCount(1)
            ->and($results->first()->title)->toBe('Q-2026-001')
            ->and($results->first()->url)->toContain('/'.$mine->id.'/edit');
    }
});
