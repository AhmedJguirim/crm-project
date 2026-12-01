<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * FEAT-169: the VAT exempt note of an invoice (default from Organization Settings, snapshot, locked once issued).
 */

const EXEMPT_NOTE_DEFAULT = 'TVA non applicable, art. 293 B du CGI';
const EXEMPT_NOTE_OVERRIDE = 'Autoliquidation – article 283-2 du CGI';

beforeEach(function () {
    Carbon::setTestNow('2026-03-10 12:00:00');

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->acme = Organization::factory()->timezone('UTC')->create([
        'name' => 'Acme Studio',
        'created_by' => $this->olga->id,
        'tax_exempt_note' => EXEMPT_NOTE_DEFAULT,
    ]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Jane Roe']);

    $this->makeExemptInvoice = function (InvoiceStatus $status = InvoiceStatus::Draft, ?string $note = EXEMPT_NOTE_DEFAULT, array $attributes = []): Invoice {
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->acme->id,
            'contact_id' => $this->contact->id,
            'status' => InvoiceStatus::Draft,
            'amount' => '100.00',
            'amount_paid' => 0,
            'paid_at' => null,
            'due_at' => '2026-03-20',
            'tax_exempt_note' => $note,
            ...$attributes,
        ]);
        app(InvoiceLines::class)->replace($invoice, [invoiceLineState('Audit', '1', '100.00', '0')]);

        if ($status !== InvoiceStatus::Draft) {
            $invoice->forceFill(['status' => $status])->save();
        }

        return $invoice->refresh();
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

function exemptNotePdfHtml(Invoice $invoice): string
{
    $invoice = Invoice::query()->findOrFail($invoice->id);

    return view('pdf.invoice', [
        'invoice' => $invoice->load(['contact', 'deal.pipelineStage', 'organization', 'lines']),
        'organization' => $invoice->organization,
        'logoDataUri' => null,
    ])->render();
}

function exemptNoteViewText(Invoice $invoice): string
{
    $html = Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])->assertSuccessful()->html();
    $html = preg_replace('#<(style|script)\b.*?</\1>#s', '', $html);

    return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
}

test('a new invoice is prefilled with the organization default and stores it', function () {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->assertFormSet(['tax_exempt_note' => EXEMPT_NOTE_DEFAULT])
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00')]])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Invoice::query()->sole()->tax_exempt_note)->toBe(EXEMPT_NOTE_DEFAULT);
});

test('the creator overrides or clears the default', function () {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00')], 'tax_exempt_note' => EXEMPT_NOTE_OVERRIDE])
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00')], 'tax_exempt_note' => ''])
        ->call('create')
        ->assertHasNoFormErrors();

    $notes = Invoice::query()->orderBy('id')->pluck('tax_exempt_note')->all();

    expect($notes)->toBe([EXEMPT_NOTE_OVERRIDE, null]);
});

test('no default, no note', function () {
    Repeater::fake();
    $this->acme->update(['tax_exempt_note' => null]);
    Filament::setTenant($this->acme);

    Livewire::test(CreateInvoice::class)
        ->assertFormSet(['tax_exempt_note' => null])
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00')]])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Invoice::query()->sole()->tax_exempt_note)->toBeNull();
});

test('the deal prefill keeps the default', function () {
    $deal = Deal::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'created_by' => $this->olga->id,
        'title' => 'TechCorp Infra Expansion',
        'value' => '85000.00',
    ]);

    Livewire::test(CreateInvoice::class, ['prefillDealId' => (string) $deal->id])
        ->assertFormSet(['deal_id' => $deal->id, 'tax_exempt_note' => EXEMPT_NOTE_DEFAULT]);
});

test('changing the default later never changes an existing invoice', function () {
    $invoice = ($this->makeExemptInvoice)();

    $this->acme->update(['tax_exempt_note' => 'Exonération de TVA, article 262 ter I du CGI']);

    expect($invoice->fresh()->tax_exempt_note)->toBe(EXEMPT_NOTE_DEFAULT)
        ->and(exemptNotePdfHtml($invoice))->toContain(EXEMPT_NOTE_DEFAULT)->not->toContain('article 262 ter')
        ->and(exemptNoteViewText($invoice))->toContain(EXEMPT_NOTE_DEFAULT)->not->toContain('article 262 ter');
});

test('an existing invoice without a note opens empty on Edit', function () {
    $invoice = ($this->makeExemptInvoice)(note: null);

    Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertFormSet(['tax_exempt_note' => null]);
});

test('a Draft note can be changed and cleared on Edit', function () {
    $invoice = ($this->makeExemptInvoice)();

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()]);

    $page->fillForm(['tax_exempt_note' => EXEMPT_NOTE_OVERRIDE])->call('save')->assertHasNoFormErrors();
    expect($invoice->fresh()->tax_exempt_note)->toBe(EXEMPT_NOTE_OVERRIDE);

    $page->fillForm(['tax_exempt_note' => ''])->call('save')->assertHasNoFormErrors();
    expect($invoice->fresh()->tax_exempt_note)->toBeNull();
});

test('the invoice note is trimmed and a blank one is stored as null', function () {
    $invoice = ($this->makeExemptInvoice)();

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()]);

    $page->fillForm(['tax_exempt_note' => '  '.EXEMPT_NOTE_OVERRIDE.'  '])->call('save')->assertHasNoFormErrors();
    expect($invoice->fresh()->tax_exempt_note)->toBe(EXEMPT_NOTE_OVERRIDE);

    $page->fillForm(['tax_exempt_note' => " \n "])->call('save')->assertHasNoFormErrors();
    expect($invoice->fresh()->tax_exempt_note)->toBeNull();
});

test('an issued invoice note is locked', function (InvoiceStatus $status) {
    $invoice = ($this->makeExemptInvoice)($status);

    Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertFormFieldDisabled('tax_exempt_note')
        ->assertSee("The VAT exempt note can't change once the invoice is issued.");
})->with([InvoiceStatus::Sent, InvoiceStatus::Overdue, InvoiceStatus::Cancelled]);

test('a Draft shows the normal helper text and an enabled field', function () {
    $invoice = ($this->makeExemptInvoice)();

    Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertFormFieldEnabled('tax_exempt_note')
        ->assertSee('Printed under the totals, e.g. when no VAT applies.');
});

test('the length limit on the invoice', function () {
    $invoice = ($this->makeExemptInvoice)();

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->fillForm(['tax_exempt_note' => str_repeat('é', 501)])
        ->call('save');

    expect($page->errors()->get('data.tax_exempt_note'))->toBe(['The VAT exempt note field must not be greater than 500 characters.'])
        ->and($invoice->fresh()->tax_exempt_note)->toBe(EXEMPT_NOTE_DEFAULT);

    $page->fillForm(['tax_exempt_note' => str_repeat('é', 500)])->call('save')->assertHasNoFormErrors();

    expect($invoice->fresh()->tax_exempt_note)->toBe(str_repeat('é', 500));
});

test('the PDF prints the note under the totals, before the notes', function () {
    $invoice = ($this->makeExemptInvoice)(attributes: ['notes' => 'Thanks for your business']);

    $html = exemptNotePdfHtml($invoice);

    expect($html)->toContain('<div class="tax-exempt-note">'.EXEMPT_NOTE_DEFAULT.'</div>')
        ->and(strpos($html, '</table>'))->toBeLessThan(strpos($html, 'tax-exempt-note">'))
        ->and(strpos($html, 'tax-exempt-note">'))->toBeLessThan(strpos($html, 'Thanks for your business'));

    $this->get(route('invoices.pdf', $invoice))->assertOk()->assertHeader('content-type', 'application/pdf');
});

test('the note prints on a taxed invoice too', function () {
    $invoice = ($this->makeExemptInvoice)();
    app(InvoiceLines::class)->replace($invoice, [
        invoiceLineState('Audit', '1', '100.00', '20'),
        invoiceLineState('Exempt fee', '1', '10.00', '0'),
    ]);

    expect(exemptNotePdfHtml($invoice))->toContain('Tax 20%')->toContain('<div class="tax-exempt-note">');
});

test('no note, no block', function () {
    $invoice = ($this->makeExemptInvoice)(note: null);

    expect(exemptNotePdfHtml($invoice))->not->toContain('class="tax-exempt-note"');
});

test('the View page shows the note after the total only when set', function () {
    $invoice = ($this->makeExemptInvoice)();

    expect(exemptNoteViewText($invoice))->toMatch('/Total \$100\.00 VAT exempt note '.preg_quote(EXEMPT_NOTE_DEFAULT, '/').'/');

    $invoice->update(['tax_exempt_note' => null]);

    expect(exemptNoteViewText($invoice))->not->toContain('VAT exempt note');
});
