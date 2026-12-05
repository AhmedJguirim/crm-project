<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Support\OrganizationLogo;
use Filament\Facades\Filament;

/*
 * FEAT-202: a company name is printed on the invoice PDF as escaped text.
 */

test('a company name with markup is printed as text', function () {
    $olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $olga->id]);
    $acme->members()->attach($olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->actingAs($olga);
    Filament::setTenant($acme);

    $company = Company::factory()->create(['organization_id' => $acme->id, 'name' => '<img src=x onerror=alert(1)>']);
    $contact = Contact::factory()->create(['organization_id' => $acme->id]);
    $invoice = Invoice::factory()->create([
        'organization_id' => $acme->id,
        'contact_id' => $contact->id,
        'status' => InvoiceStatus::Sent,
        'amount' => 100,
    ]);
    $invoice->update(['company_id' => $company->id, 'contact_id' => null]);

    $html = view('pdf.invoice', [
        'invoice' => $invoice->load(['contact', 'company', 'deal.pipelineStage', 'organization']),
        'organization' => $acme,
        'logoDataUri' => OrganizationLogo::dataUri($acme),
    ])->render();

    expect($html)->toContain('&lt;img src=x onerror=alert(1)&gt;')
        ->not->toContain('<img src=x');
});
