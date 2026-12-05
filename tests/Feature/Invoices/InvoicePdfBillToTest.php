<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Models\Address;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Support\OrganizationLogo;
use Filament\Facades\Filament;

/*
 * FEAT-202: the "Bill To" block of the invoice PDF prints the company billed, with the contact as "Attn:".
 */

function billToPdfHtml(Invoice $invoice): string
{
    $organization = $invoice->organization()->first();

    return view('pdf.invoice', [
        'invoice' => $invoice->load(['contact', 'company', 'deal.pipelineStage', 'organization']),
        'organization' => $organization,
        'logoDataUri' => OrganizationLogo::dataUri($organization),
    ])->render();
}

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->globex = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA']);
    $this->contact = Contact::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Zoé Martin',
        'email' => 'zoe@client.test',
        'phone' => '+216 71 000 000',
    ]);

    $this->makeInvoice = fn (?Company $company, ?Contact $contact): Invoice => tap(Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'invoice_number' => 'INV-2026-001',
        'amount' => 1200,
        'status' => InvoiceStatus::Sent,
    ]), fn (Invoice $invoice) => $invoice->update(['company_id' => $company?->id, 'contact_id' => $contact?->id]));
});

test('billed to a company with a contact', function () {
    $html = billToPdfHtml(($this->makeInvoice)($this->globex, $this->contact));

    expect($html)->toContain('<strong>Globex SA</strong>')
        ->toContain('Attn: Zoé Martin')
        ->toContain('zoe@client.test')
        ->toContain('+216 71 000 000');
});

test('billed to a company only', function () {
    $html = billToPdfHtml(($this->makeInvoice)($this->globex, null));

    expect($html)->toContain('<strong>Globex SA</strong>')
        ->not->toContain('Attn:')
        ->not->toContain('zoe@client.test');
});

test('a contact-only invoice is unchanged', function () {
    $html = billToPdfHtml(($this->makeInvoice)(null, $this->contact));

    expect($html)->toContain('<strong>Zoé Martin</strong>')
        ->toContain('zoe@client.test')
        ->not->toContain('Attn:');
});

test('a deleted company prints its plain name', function () {
    $invoice = ($this->makeInvoice)($this->globex, $this->contact);
    $this->globex->delete();

    $html = billToPdfHtml(Invoice::query()->findOrFail($invoice->id));

    expect($html)->toContain('<strong>Globex SA</strong>')->not->toContain('(deleted)');
});

test('the PDF of a company-only invoice downloads', function () {
    $invoice = ($this->makeInvoice)($this->globex, null);

    $this->get(route('invoices.pdf', $invoice))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

describe('the copied billing address (FEAT-204)', function () {
    beforeEach(function () {
        $this->address = Address::factory()->create([
            'organization_id' => $this->acme->id,
            'street' => '12 Rue de Marseille',
            'zip' => '1000',
            'city' => 'Tunis',
            'country' => 'Tunisia',
        ]);
        $this->globex->update(['address_id' => $this->address->id]);

        $this->issued = function (): Invoice {
            $invoice = Invoice::factory()->create([
                'organization_id' => $this->acme->id,
                'company_id' => $this->globex->id,
                'contact_id' => $this->contact->id,
                'invoice_number' => 'INV-2026-002',
                'amount' => 1200,
                'status' => InvoiceStatus::Draft,
            ]);
            $invoice->update(['status' => InvoiceStatus::Sent]);

            return Invoice::query()->findOrFail($invoice->id);
        };
    });

    test('an issued company invoice prints the copied address between the name and Attn', function () {
        $html = billToPdfHtml(($this->issued)());

        $positions = array_map(fn (string $needle): int|false => strpos($html, $needle), [
            '<strong>Globex SA</strong><br>',
            '12 Rue de Marseille<br>',
            '1000 Tunis<br>',
            'Tunisia<br>',
            'Attn: Zoé Martin',
        ]);

        expect($positions)->each->not->toBeFalse()
            ->and($positions)->toBe(collect($positions)->sort()->values()->all());
    });

    test('a company street containing markup is printed escaped', function () {
        $this->address->update(['street' => '<b>Bold</b> & Co']);

        $html = billToPdfHtml(($this->issued)());

        expect($html)->toContain('&lt;b&gt;Bold&lt;/b&gt; &amp; Co')->not->toContain('<b>Bold</b>');
    });

    test('the PDF downloads with the address', function () {
        $this->get(route('invoices.pdf', ($this->issued)()))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    });
});
