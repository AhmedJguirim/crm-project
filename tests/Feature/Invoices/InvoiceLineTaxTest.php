<?php

use App\Enums\InvoiceStatus;
use App\Exceptions\InvoiceLinesRefused;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow('2026-02-21 12:00:00');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->makeLinesInvoice = fn (InvoiceStatus $status = InvoiceStatus::Draft, string $amount = '100.00', array $attributes = []): Invoice => Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'amount' => $amount,
        'amount_paid' => 0,
        'status' => $status,
        'due_at' => '2026-02-26',
        'paid_at' => null,
        ...$attributes,
    ]);
    $this->invoice = ($this->makeLinesInvoice)(attributes: ['invoice_number' => 'INV-2026-0001']);
    $this->replaceLines = fn (array $lines, ?Invoice $invoice = null) => app(InvoiceLines::class)->replace($invoice ?? $this->invoice, $lines);
    $this->taxLine = fn (string $quantity, string $unitPrice, mixed $rate = null, string $description = 'Item'): array => [
        'description' => $description,
        'quantity' => $quantity,
        'unit_price' => $unitPrice,
        ...($rate === null ? [] : ['tax_rate' => $rate]),
    ];
});

afterEach(function () {
    Carbon::setTestNow();
});

test('lines without a rate keep today\'s totals', function () {
    ($this->replaceLines)([
        ['description' => 'Discovery workshop', 'quantity' => '1.5', 'unit_price' => '33.33'],
        ['description' => 'Hosting', 'quantity' => '3', 'unit_price' => '1200'],
    ]);

    $invoice = $this->invoice->fresh();

    expect($invoice->lines->pluck('tax_rate')->all())->toBe(['0.00', '0.00'])
        ->and($invoice->lines->pluck('line_tax')->all())->toBe(['0.00', '0.00'])
        ->and($invoice->amount)->toBe('3650.00')
        ->and($invoice->tax_total)->toBe('0.00')
        ->and($invoice->subtotal())->toBe('3650.00');
});

test('a null rate counts as 0', function () {
    ($this->replaceLines)([[...($this->taxLine)('1', '10.00'), 'tax_rate' => null]]);

    expect($this->invoice->fresh()->amount)->toBe('10.00')
        ->and($this->invoice->lines()->first()->tax_rate)->toBe('0.00');
});

test('several rates are stored per line and summed on the invoice', function () {
    ($this->replaceLines)([
        ($this->taxLine)('1', '100.00', '20', 'Audit'),
        ($this->taxLine)('2', '25.00', '5.5', 'Books'),
        ($this->taxLine)('1', '10.00', '0', 'Exempt fee'),
    ]);

    $invoice = $this->invoice->fresh();

    expect($invoice->lines->pluck('tax_rate')->all())->toBe(['20.00', '5.50', '0.00'])
        ->and($invoice->lines->pluck('line_tax')->all())->toBe(['20.00', '2.75', '0.00'])
        ->and($invoice->amount)->toBe('182.75')
        ->and($invoice->tax_total)->toBe('22.75')
        ->and($invoice->subtotal())->toBe('160.00');
});

test('the tax of a line is rounded half up to the cent', function (string $quantity, string $unitPrice, string $rate, string $total, string $tax, string $amount) {
    ($this->replaceLines)([($this->taxLine)($quantity, $unitPrice, $rate)]);

    $line = $this->invoice->lines()->first();

    expect($line->line_total)->toBe($total)
        ->and($line->line_tax)->toBe($tax)
        ->and($this->invoice->fresh()->amount)->toBe($amount);
})->with([
    'twenty percent of 19.99' => ['1', '19.99', '20', '19.99', '4.00', '23.99'],
    'half a cent rounds up' => ['1', '0.05', '10', '0.05', '0.01', '0.06'],
    'below half a cent rounds up when 0.005' => ['1', '0.04', '12.5', '0.04', '0.01', '0.05'],
    'a rate of 100' => ['1', '100.00', '100', '100.00', '100.00', '200.00'],
    'just below the half cent' => ['1', '0.09', '5.5', '0.09', '0.00', '0.09'],
    'a rate of 0.01' => ['1', '9999999.99', '0.01', '9999999.99', '1000.00', '10000999.99'],
]);

test('three small lines at the same rate are rounded one by one', function () {
    ($this->replaceLines)([
        ($this->taxLine)('1', '0.10', '5.5', 'A'),
        ($this->taxLine)('1', '0.10', '5.5', 'B'),
        ($this->taxLine)('1', '0.10', '5.5', 'C'),
    ]);

    $invoice = $this->invoice->fresh();

    expect($invoice->lines->pluck('line_tax')->all())->toBe(['0.01', '0.01', '0.01'])
        ->and($invoice->tax_total)->toBe('0.03')
        ->and($invoice->amount)->toBe('0.33');
});

test('an invalid rate is refused and nothing is written', function (mixed $rate) {
    $before = $this->invoice->fresh();

    expect(fn () => ($this->replaceLines)([($this->taxLine)('1', '10.00', $rate)]))
        ->toThrow(InvoiceLinesRefused::class, 'The tax rate of line 1 must be a number from 0 to 100 with at most 2 decimals.');

    expect($before->fresh()->amount)->toBe('100.00')
        ->and($before->fresh()->tax_total)->toBe('0.00')
        ->and($before->lines()->count())->toBe(0);
})->with([
    'above 100' => '100.01',
    'negative' => '-5',
    'three decimals' => '20.555',
    'four digits' => '1000',
    'text' => 'abc',
    'comma' => '20,5',
    'integer' => 20,
    'float' => 19.6,
    'array' => [['20']],
    'empty string' => '',
    'trailing newline' => "20\n",
    'padded' => ' 20',
]);

test('an invalid rate on a later line names that line', function () {
    expect(fn () => ($this->replaceLines)([($this->taxLine)('1', '10.00', '20'), ($this->taxLine)('1', '10.00', 'x')]))
        ->toThrow(InvoiceLinesRefused::class, 'The tax rate of line 2 must be');

    expect($this->invoice->lines()->count())->toBe(0);
});

test('the gross total is capped', function () {
    expect(fn () => ($this->replaceLines)([($this->taxLine)('1', '90000000.00', '20')]))
        ->toThrow(InvoiceLinesRefused::class, "The invoice total can't be more than \$99,999,999.99.");

    expect($this->invoice->fresh()->amount)->toBe('100.00')
        ->and($this->invoice->lines()->count())->toBe(0);

    ($this->replaceLines)([($this->taxLine)('1', '99999999.99', '0')]);

    expect($this->invoice->fresh()->amount)->toBe('99999999.99');
});

test('the database refuses an inconsistent line', function () {
    $insert = fn (string $rate, string $tax) => DB::transaction(fn () => InvoiceLine::query()->create([
        'organization_id' => $this->org->id,
        'invoice_id' => $this->invoice->id,
        'position' => 1,
        'description' => 'Raw',
        'quantity' => '1.00',
        'unit_price' => '100.00',
        'line_total' => '100.00',
        'tax_rate' => $rate,
        'line_tax' => $tax,
    ]));

    expect(fn () => $insert('20.00', '19.99'))->toThrow(QueryException::class, 'invoice_lines_line_tax_check')
        ->and(fn () => $insert('100.01', '100.01'))->toThrow(QueryException::class, 'invoice_lines_tax_rate_range_check')
        ->and(fn () => $insert('-1.00', '-1.00'))->toThrow(QueryException::class, 'invoice_lines_tax_rate_range_check');

    expect($insert('20.00', '20.00')->line_tax)->toBe('20.00');
});

test('the database refuses a negative tax total', function () {
    expect(fn () => DB::transaction(fn () => $this->invoice->forceFill(['tax_total' => '-0.01'])->save()))
        ->toThrow(QueryException::class, 'invoices_tax_total_not_negative_check');
});

test('the stand-in line has no tax', function () {
    $invoice = ($this->makeLinesInvoice)(amount: '250.00', attributes: ['invoice_number' => 'INV-2026-0002']);

    $line = $invoice->displayLines()->first();

    expect($line->tax_rate)->toBe('0.00')
        ->and($line->line_tax)->toBe('0.00');

    expect(app(InvoiceLines::class)->storeSingleLine($invoice))->toBeTrue();

    $stored = $invoice->lines()->first();

    expect($stored->tax_rate)->toBe('0.00')
        ->and($stored->line_tax)->toBe('0.00')
        ->and($invoice->fresh()->tax_total)->toBe('0.00')
        ->and($invoice->fresh()->amount)->toBe('250.00');
});

test('rewriting the lines without tax clears the old tax', function () {
    ($this->replaceLines)([
        ($this->taxLine)('1', '100.00', '20', 'Audit'),
        ($this->taxLine)('2', '25.00', '5.5', 'Books'),
        ($this->taxLine)('1', '10.00', '0', 'Exempt fee'),
    ]);

    expect($this->invoice->fresh()->tax_total)->toBe('22.75');

    ($this->replaceLines)([($this->taxLine)('1', '50.00')]);

    $invoice = $this->invoice->fresh();

    expect($invoice->amount)->toBe('50.00')
        ->and($invoice->tax_total)->toBe('0.00')
        ->and($invoice->lines)->toHaveCount(1);
});

test('the Draft-only rule is unchanged', function () {
    $sent = ($this->makeLinesInvoice)(InvoiceStatus::Sent, '100.00', ['invoice_number' => 'INV-2026-0003']);

    expect(fn () => ($this->replaceLines)([($this->taxLine)('1', '10.00', '20')], $sent))
        ->toThrow(InvoiceLinesRefused::class, "The lines can't change once the invoice is issued.");

    expect($sent->fresh()->tax_total)->toBe('0.00')
        ->and($sent->fresh()->amount)->toBe('100.00')
        ->and($sent->lines()->count())->toBe(0);
});

test('tax_total cannot be mass assigned', function () {
    $invoice = $this->invoice->fresh()->fill(['tax_total' => '50.00']);

    expect($invoice->tax_total)->toBe('0.00');
});

test('a tax rate on one organization\'s invoice never touches another invoice', function () {
    $other = ($this->makeLinesInvoice)(attributes: ['invoice_number' => 'INV-2026-0009']);

    ($this->replaceLines)([($this->taxLine)('1', '100.00', '20')]);

    expect($other->fresh()->tax_total)->toBe('0.00')
        ->and($other->fresh()->amount)->toBe('100.00')
        ->and($other->lines()->count())->toBe(0);
});
