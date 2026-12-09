<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use App\Support\LineMath;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-03-10 12:00:00');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Roe']);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'created_by' => $this->user->id,
        'title' => 'TechCorp Infra Expansion',
        'value' => '85000.00',
    ]);

    $this->makeFormInvoice = function (InvoiceStatus $status = InvoiceStatus::Draft, array $lines = [], array $attributes = []): Invoice {
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->org->id,
            'contact_id' => $this->contact->id,
            'status' => InvoiceStatus::Draft,
            'amount' => '100.00',
            'amount_paid' => 0,
            'paid_at' => null,
            'due_at' => '2026-03-20',
            ...$attributes,
        ]);

        if ($lines !== []) {
            app(InvoiceLines::class)->replace($invoice, $lines);
        }

        if ($status !== InvoiceStatus::Draft) {
            $invoice->forceFill(['status' => $status])->save();
        }

        return $invoice->refresh();
    };
    $this->threeLines = [
        invoiceLineState('Audit', '1', '100.00', '20'),
        invoiceLineState('Books', '2', '25.00', '5.5'),
        invoiceLineState('Exempt fee', '1', '10.00', '0'),
    ];
    $this->createPage = fn (array $lines): Testable => Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => $lines]);
    $this->lineRates = fn (Invoice $invoice): array => $invoice->lines()->orderBy('position')->get()->map(fn (InvoiceLine $line): array => [$line->tax_rate, $line->line_tax])->all();
    $this->nothingWritten = function (): void {
        expect(Invoice::query()->count())->toBe(0)
            ->and(InvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0);
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

test('a new invoice starts with one line at rate 0', function () {
    $page = Livewire::test(CreateInvoice::class);
    $line = collect($page->get('data.lines'))->first();

    expect((string) $line['tax_rate'])->toBe('0')
        ->and((string) $line['quantity'])->toBe('1');
});

test('the preview shows subtotal, tax and total as the user types', function () {
    Repeater::fake();

    $page = ($this->createPage)($this->threeLines)
        ->assertSee('$160.00')
        ->assertSee('$22.75')
        ->assertSee('$182.75');

    $page->fillForm(['currency' => 'EUR'])
        ->assertSee('€160.00')
        ->assertSee('€22.75')
        ->assertSee('€182.75');
});

test('creating the invoice stores what the preview showed', function () {
    Repeater::fake();

    ($this->createPage)($this->threeLines)->call('create')->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->amount)->toBe('182.75')
        ->and($invoice->tax_total)->toBe('22.75')
        ->and($invoice->subtotal())->toBe('160.00')
        ->and(($this->lineRates)($invoice))->toBe([['20.00', '20.00'], ['5.50', '2.75'], ['0.00', '0.00']]);
});

test('rounding is per line in the preview too', function () {
    Repeater::fake();

    $page = ($this->createPage)([
        invoiceLineState('A', '1', '0.10', '5.5'),
        invoiceLineState('B', '1', '0.10', '5.5'),
        invoiceLineState('C', '1', '0.10', '5.5'),
    ])->assertSee('$0.30')->assertSee('$0.03')->assertSee('$0.33');

    $page->call('create')->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->amount)->toBe('0.33')
        ->and($invoice->tax_total)->toBe('0.03');
});

test('a blank rate counts as 0', function () {
    Repeater::fake();

    ($this->createPage)([invoiceLineState('Audit', '1', '100.00', '')])->call('create')->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->lines()->sole()->tax_rate)->toBe('0.00')
        ->and($invoice->amount)->toBe('100.00')
        ->and($invoice->tax_total)->toBe('0.00');
});

test('the deal prefill stores rate 0', function () {
    Livewire::withQueryParams(['deal' => $this->deal->id])
        ->test(CreateInvoice::class)
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->lines()->sole()->tax_rate)->toBe('0.00')
        ->and($invoice->amount)->toBe('85000.00');
});

test('an invalid rate is refused under the field and nothing is written', function (string $rate) {
    Repeater::fake();

    $page = ($this->createPage)([invoiceLineState('Audit', '1', '100.00', $rate)])->call('create');

    expect($page->errors()->get('data.lines.0.tax_rate'))->toBe(['Enter a tax rate from 0 to 100 with at most 2 decimals.']);
    ($this->nothingWritten)();
})->with(['100.01', '-5', '20.555', 'abc', '1e2']);

test('rate 100 and a rate with 2 decimals are accepted', function () {
    Repeater::fake();

    ($this->createPage)([
        invoiceLineState('A', '1', '50.00', '100'),
        invoiceLineState('B', '1', '19.99', '19.60'),
    ])->call('create')->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->lines()->orderBy('position')->pluck('line_tax')->all())->toBe(['50.00', '3.92'])
        ->and($invoice->tax_total)->toBe('53.92')
        ->and($invoice->amount)->toBe('123.91');
});

test('the edit page shows the stored rates and totals', function () {
    $invoice = ($this->makeFormInvoice)(lines: $this->threeLines);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->assertSee('$160.00')
        ->assertSee('$22.75')
        ->assertSee('$182.75');

    $rates = collect($page->get('data.lines'))->values()->pluck('tax_rate')->map(fn (mixed $rate): string => number_format((float) $rate, 2, '.', ''))->all();

    expect($rates)->toBe(['20.00', '5.50', '0.00']);
});

test('saving another field of a taxed draft keeps its taxes', function () {
    $invoice = ($this->makeFormInvoice)(lines: $this->threeLines);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->fillForm(['notes' => 'Thanks'])
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice->refresh();

    expect($invoice->notes)->toBe('Thanks')
        ->and($invoice->amount)->toBe('182.75')
        ->and($invoice->tax_total)->toBe('22.75')
        ->and($invoice->lines()->orderBy('position')->pluck('tax_rate')->all())->toBe(['20.00', '5.50', '0.00']);
});

test('changing a rate on a draft rewrites the tax', function () {
    $invoice = ($this->makeFormInvoice)(lines: $this->threeLines);
    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id]);
    $key = array_key_first($page->get('data.lines'));

    $page->set("data.lines.{$key}.tax_rate", '10')->call('save')->assertHasNoFormErrors();

    $invoice->refresh();

    expect($invoice->amount)->toBe('172.75')
        ->and($invoice->tax_total)->toBe('12.75');
});

test('an issued invoice shows its stored totals and its rates are locked', function () {
    $invoice = ($this->makeFormInvoice)(InvoiceStatus::Sent, $this->threeLines);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->assertFormFieldIsDisabled('lines')
        ->assertSee('$160.00')
        ->assertSee('$22.75')
        ->assertSee('$182.75');
});

test('a member sets a rate on a draft', function () {
    $member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($member, ['role' => OrganizationRole::Member->value]);
    $invoice = ($this->makeFormInvoice)(lines: [invoiceLineState('M', '1', '10.00')], attributes: ['created_by' => $member->id]);

    $this->actingAs($member);
    Filament::setTenant($this->org);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id]);
    $key = array_key_first($page->get('data.lines'));

    $page->set("data.lines.{$key}.tax_rate", '20')->call('save')->assertHasNoFormErrors();

    $invoice->refresh();

    expect($invoice->amount)->toBe('12.00')
        ->and($invoice->tax_total)->toBe('2.00');
});

test('previewTotals sums per line with the stored rounding and ignores junk', function () {
    expect(LineMath::previewTotals($this->threeLines))->toBe(['subtotal' => 16000, 'tax' => 2275, 'total' => 18275])
        ->and(LineMath::previewTotals([invoiceLineState('A', '1', '100.00', 'abc')]))->toBe(['subtotal' => 10000, 'tax' => 0, 'total' => 10000])
        ->and(LineMath::previewTotals(['junk', invoiceLineState('A', '1', '10.00', '10')]))->toBe(['subtotal' => 1000, 'tax' => 100, 'total' => 1100])
        ->and(LineMath::previewTotals([]))->toBe(['subtotal' => 0, 'tax' => 0, 'total' => 0]);
});
