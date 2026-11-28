<?php

use App\Enums\Currency;
use App\Enums\InvoicePaymentKind;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\InvoiceLinesRefused;
use App\Filament\Resources\Invoices\Tables\InvoicesTable;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\User;
use App\Services\Invoices\InvoiceLedger;
use App\Services\Invoices\InvoiceLines;
use App\Support\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

    $this->threeLines = [
        ['description' => 'Discovery workshop', 'quantity' => '1.5', 'unit_price' => '33.33'],
        ['description' => '  Hosting  ', 'quantity' => '3', 'unit_price' => '1200'],
        ['description' => 'Rounding check', 'quantity' => '0.33', 'unit_price' => '0.15'],
    ];
    $this->replaceLines = fn (array $lines, ?Invoice $invoice = null) => app(InvoiceLines::class)->replace($invoice ?? $this->invoice, $lines);
    $this->oneLine = fn (string $quantity, string $unitPrice, string $description = 'Fixed fee'): array => [['description' => $description, 'quantity' => $quantity, 'unit_price' => $unitPrice]];
    $this->assertUntouched = function (Invoice $invoice, string $amount = '100.00', int $lines = 0): void {
        expect($invoice->fresh()->amount)->toBe($amount)
            ->and($invoice->lines()->count())->toBe($lines);
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

test('lines replace the amount with their rounded sum', function () {
    ($this->replaceLines)($this->threeLines);

    $lines = $this->invoice->fresh()->lines;

    expect($lines->pluck('position')->all())->toBe([1, 2, 3])
        ->and($lines->pluck('description')->all())->toBe(['Discovery workshop', 'Hosting', 'Rounding check'])
        ->and($lines->pluck('quantity')->all())->toBe(['1.50', '3.00', '0.33'])
        ->and($lines->pluck('unit_price')->all())->toBe(['33.33', '1200.00', '0.15'])
        ->and($lines->pluck('line_total')->all())->toBe(['50.00', '3600.00', '0.05'])
        ->and($lines->pluck('organization_id')->unique()->all())->toBe([$this->org->id])
        ->and($this->invoice->amount)->toBe('3650.05')
        ->and(DB::table('invoices')->where('id', $this->invoice->id)->value('amount'))->toBe('3650.05');
});

test('a second replace rewrites the lines', function () {
    ($this->replaceLines)($this->threeLines);
    ($this->replaceLines)(($this->oneLine)('1', '500.00'));

    $lines = $this->invoice->fresh()->lines;

    expect($lines)->toHaveCount(1)
        ->and($lines->first()->position)->toBe(1)
        ->and($lines->first()->line_total)->toBe('500.00')
        ->and($this->invoice->amount)->toBe('500.00')
        ->and(InvoiceLine::query()->count())->toBe(1);
});

test('an invoice in another state refuses and nothing changes', function (InvoiceStatus $status, ?string $paid, string $message) {
    $invoice = ($this->makeLinesInvoice)(InvoiceStatus::Draft);
    ($this->replaceLines)(($this->oneLine)('2', '50.00'), $invoice);

    if ($paid !== null && $status !== InvoiceStatus::Draft) {
        $invoice->forceFill(['status' => InvoiceStatus::Sent])->save();
        app(InvoiceLedger::class)->record($invoice, InvoicePaymentKind::Payment, $paid, '2026-02-20', PaymentMethod::BankTransfer, null, $this->user);
    }

    $invoice->forceFill(['status' => $status])->save();

    if ($paid !== null && $status === InvoiceStatus::Draft) {
        InvoicePayment::factory()->create(['invoice_id' => $invoice->id, 'amount' => $paid]);
    }

    $before = $invoice->fresh()->only(['amount', 'amount_paid']);

    expect(fn () => ($this->replaceLines)(($this->oneLine)('1', '500.00'), $invoice))
        ->toThrow(InvoiceLinesRefused::class, $message);

    expect($invoice->fresh()->only(['amount', 'amount_paid']))->toBe($before)
        ->and($invoice->lines()->pluck('line_total')->all())->toBe(['100.00']);
})->with([
    'sent' => [InvoiceStatus::Sent, null, "The lines can't change once the invoice is issued."],
    'overdue' => [InvoiceStatus::Overdue, null, "The lines can't change once the invoice is issued."],
    'cancelled' => [InvoiceStatus::Cancelled, null, "The lines can't change once the invoice is issued."],
    'partial' => [InvoiceStatus::Partial, '40.00', "The lines can't change once the invoice is issued."],
    'paid' => [InvoiceStatus::Paid, '100.00', "The lines can't change once the invoice is issued."],
    'reopened draft with a payment' => [InvoiceStatus::Draft, '40.00', "The lines can't change once a payment is recorded."],
]);

test('a draft with an amount paid but no ledger row is refused too', function () {
    $this->invoice->forceFill(['amount_paid' => '10.00'])->save();

    expect(fn () => ($this->replaceLines)(($this->oneLine)('1', '50.00')))
        ->toThrow(InvoiceLinesRefused::class, "The lines can't change once a payment is recorded.");

    ($this->assertUntouched)($this->invoice);
});

test('the invoice is issued while the change waits', function () {
    $stale = Invoice::query()->findOrFail($this->invoice->id);
    Invoice::query()->findOrFail($this->invoice->id)->forceFill(['status' => InvoiceStatus::Sent])->save();

    expect(fn () => ($this->replaceLines)(($this->oneLine)('1', '50.00'), $stale))
        ->toThrow(InvoiceLinesRefused::class, "The lines can't change once the invoice is issued.");

    ($this->assertUntouched)($this->invoice);
});

test('malformed lines are refused and nothing is written', function (array $lines, string $message) {
    expect(fn () => ($this->replaceLines)($lines))
        ->toThrow(InvoiceLinesRefused::class, $message);

    ($this->assertUntouched)($this->invoice);
})->with(function (): array {
    $line = fn (array $changes = []): array => array_merge(['description' => 'Work', 'quantity' => '1', 'unit_price' => '10.00'], $changes);
    $quantity = 'The quantity of line 1 must be a number above 0 with at most 2 decimals.';
    $price = 'The unit price of line 1 must be a number of 0 or more with at most 2 decimals.';
    $shape = 'Line 1 needs a description, a quantity and a unit price.';

    return [
        'no lines' => [[], 'An invoice needs at least one line.'],
        '101 lines' => [array_fill(0, 101, $line()), 'An invoice can have at most 100 lines.'],
        'a string line' => [[$line(), 'oops'], 'Line 2 needs a description, a quantity and a unit price.'],
        'no unit price' => [[['description' => 'Work', 'quantity' => '1']], $shape],
        'no description' => [[['quantity' => '1', 'unit_price' => '1']], $shape],
        'no quantity' => [[['description' => 'Work', 'unit_price' => '1']], $shape],
        'blank description' => [[$line(['description' => '   '])], 'Line 1 needs a description.'],
        'array description' => [[$line(['description' => ['x']])], 'Line 1 needs a description.'],
        'no-break space only' => [[$line(['description' => "\u{00A0}"])], 'Line 1 needs a description.'],
        'control character only' => [[$line(['description' => "\x01"])], 'Line 1 needs a description.'],
        'null bytes only' => [[$line(['description' => "\0\0"])], 'Line 1 needs a description.'],
        'invalid utf-8 description' => [[$line(['description' => "bad \xC3\x28"])], 'Line 1 needs a description.'],
        '256 characters' => [[$line(['description' => str_repeat('a', 256)])], "The description of line 1 can't be longer than 255 characters."],
        '256 multibyte characters' => [[$line(['description' => str_repeat('é', 256)])], "The description of line 1 can't be longer than 255 characters."],
        'quantity 0' => [[$line(['quantity' => '0'])], $quantity],
        'quantity 0.00' => [[$line(['quantity' => '0.00'])], $quantity],
        'quantity 3 decimals' => [[$line(['quantity' => '1.505'])], $quantity],
        'quantity negative' => [[$line(['quantity' => '-1'])], $quantity],
        'quantity float' => [[$line(['quantity' => 1.5])], $quantity],
        'quantity int' => [[$line(['quantity' => 1])], $quantity],
        'quantity exponent' => [[$line(['quantity' => '1e3'])], $quantity],
        'quantity padded' => [[$line(['quantity' => ' 5'])], $quantity],
        'quantity trailing newline' => [[$line(['quantity' => "5\n"])], $quantity],
        'quantity array' => [[$line(['quantity' => ['1']])], $quantity],
        'quantity null' => [[$line(['quantity' => null])], $quantity],
        'unit price negative' => [[$line(['unit_price' => '-5.00'])], $price],
        'unit price 9 integer digits' => [[$line(['unit_price' => '123456789.00'])], $price],
        'unit price float' => [[$line(['unit_price' => 10.5])], $price],
        'unit price comma' => [[$line(['unit_price' => '1,5'])], $price],
        'unit price empty' => [[$line(['unit_price' => ''])], $price],
        'line total too large' => [[$line(['quantity' => '99999999.99', 'unit_price' => '99999999.99'])], "The total of line 1 can't be more than \$99,999,999.99."],
        'sum too large' => [array_fill(0, 2, $line(['quantity' => '1', 'unit_price' => '60000000.00'])), "The invoice total can't be more than \$99,999,999.99."],
    ];
});

test('the second line is the one reported when it is the broken one', function () {
    expect(fn () => ($this->replaceLines)([
        ['description' => 'Fine', 'quantity' => '1', 'unit_price' => '1'],
        ['description' => 'Broken', 'quantity' => '1', 'unit_price' => '-1'],
    ]))->toThrow(InvoiceLinesRefused::class, 'The unit price of line 2 must be a number of 0 or more with at most 2 decimals.');

    ($this->assertUntouched)($this->invoice);
});

test('a refusal keeps the previous lines and amount', function () {
    ($this->replaceLines)($this->threeLines);

    expect(fn () => ($this->replaceLines)(($this->oneLine)('0', '5.00')))->toThrow(InvoiceLinesRefused::class);

    ($this->assertUntouched)($this->invoice, '3650.05', 3);
});

test('exactly 100 lines are accepted', function () {
    ($this->replaceLines)(array_fill(0, InvoiceLines::MAX_LINES, ['description' => 'Work', 'quantity' => '1', 'unit_price' => '1.00']));

    ($this->assertUntouched)($this->invoice, '100.00', 100);
});

test('the largest allowed total is accepted and one cent more is not', function () {
    ($this->replaceLines)(($this->oneLine)('1', '99999999.99', 'Max'));

    expect($this->invoice->fresh()->amount)->toBe('99999999.99');

    expect(fn () => ($this->replaceLines)([
        ['description' => 'Max', 'quantity' => '1', 'unit_price' => '99999999.99'],
        ['description' => 'One cent', 'quantity' => '0.01', 'unit_price' => '1.00'],
    ]))->toThrow(InvoiceLinesRefused::class, "The invoice total can't be more than \$99,999,999.99.");

    expect($this->invoice->fresh()->amount)->toBe('99999999.99')
        ->and($this->invoice->lines()->count())->toBe(1);
});

test('the largest allowed line total is accepted at the edge of the overflow guard', function () {
    ($this->replaceLines)(($this->oneLine)('99999999.99', '1.00'));

    expect($this->invoice->fresh()->amount)->toBe('99999999.99');

    expect(fn () => ($this->replaceLines)(($this->oneLine)('99999999.99', '1.01')))
        ->toThrow(InvoiceLinesRefused::class, "The total of line 1 can't be more than \$99,999,999.99.");
});

test('a zero-priced line is allowed', function () {
    ($this->replaceLines)([
        ['description' => 'Free audit', 'quantity' => '1', 'unit_price' => '0.00'],
        ['description' => 'Fixed fee', 'quantity' => '1', 'unit_price' => '10.00'],
    ]);

    expect($this->invoice->fresh()->lines->pluck('line_total')->all())->toBe(['0.00', '10.00'])
        ->and($this->invoice->amount)->toBe('10.00');
});

test('the money message is in the invoice currency', function () {
    $invoice = ($this->makeLinesInvoice)(attributes: ['currency' => Currency::Eur, 'exchange_rate' => '1.1']);

    expect(fn () => ($this->replaceLines)(array_fill(0, 2, ['description' => 'Work', 'quantity' => '1', 'unit_price' => '60000000.00']), $invoice))
        ->toThrow(InvoiceLinesRefused::class, "The invoice total can't be more than €99,999,999.99.");
});

test('the service locks the invoice row', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    ($this->replaceLines)(($this->oneLine)('1', '5.00'));

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "invoices"') && str_contains($sql, 'for update')))->toBeTrue();
});

test('an invoice of another organization is not reachable', function () {
    $other = Organization::factory()->create();
    $foreign = Invoice::factory()->create([
        'organization_id' => $other->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $other->id])->id,
        'amount' => '200.00',
        'amount_paid' => 0,
        'status' => InvoiceStatus::Draft,
    ]);

    expect(fn () => ($this->replaceLines)(($this->oneLine)('1', '5.00'), $foreign))
        ->toThrow(ModelNotFoundException::class);

    expect(DB::table('invoices')->where('id', $foreign->id)->value('amount'))->toBe('200.00')
        ->and(DB::table('invoice_lines')->where('invoice_id', $foreign->id)->count())->toBe(0);
});

test('the lines belong to the organization of the invoice, never to the input', function () {
    ($this->replaceLines)([['description' => 'Work', 'quantity' => '1', 'unit_price' => '5.00', 'organization_id' => 999, 'invoice_id' => 999, 'line_total' => '1.00', 'position' => 9]]);

    $line = $this->invoice->lines()->sole();

    expect($line->organization_id)->toBe($this->org->id)
        ->and($line->invoice_id)->toBe($this->invoice->id)
        ->and($line->line_total)->toBe('5.00')
        ->and($line->position)->toBe(1);
});

test('lines are read in position order and scoped to the tenant', function () {
    InvoiceLine::factory()->create(['invoice_id' => $this->invoice->id, 'position' => 2]);
    InvoiceLine::factory()->create(['invoice_id' => $this->invoice->id, 'position' => 1]);

    expect($this->invoice->lines->pluck('position')->all())->toBe([1, 2]);

    $other = Organization::factory()->create();

    Filament::setTenant($other);

    expect(InvoiceLine::query()->count())->toBe(0);

    Filament::setTenant(null);

    expect(InvoiceLine::query()->count())->toBe(0);

    app(TenantContext::class)->run($this->org->id, fn () => expect(InvoiceLine::query()->count())->toBe(2));
    app(TenantContext::class)->run($other->id, fn () => expect(InvoiceLine::query()->count())->toBe(0));
});

test('the database refuses an inconsistent line', function (array $changes) {
    $attributes = array_merge([
        'organization_id' => $this->org->id,
        'invoice_id' => $this->invoice->id,
        'position' => 1,
        'description' => 'Work',
        'quantity' => '2.00',
        'unit_price' => '10.00',
        'line_total' => '20.00',
    ], $changes);

    expect(fn () => DB::transaction(fn () => InvoiceLine::create($attributes)))->toThrow(QueryException::class);
    expect(InvoiceLine::query()->count())->toBe(0);
})->with([
    'line total' => [['line_total' => '19.99']],
    'quantity zero' => [['quantity' => '0.00', 'line_total' => '0.00']],
    'negative unit price' => [['unit_price' => '-1.00', 'line_total' => '-2.00']],
    'position zero' => [['position' => 0]],
]);

test('the database accepts a consistent line and refuses a duplicate position', function () {
    InvoiceLine::create(['organization_id' => $this->org->id, 'invoice_id' => $this->invoice->id, 'position' => 1, 'description' => 'Work', 'quantity' => '2.00', 'unit_price' => '10.00', 'line_total' => '20.00']);

    expect(fn () => DB::transaction(fn () => InvoiceLine::create(['organization_id' => $this->org->id, 'invoice_id' => $this->invoice->id, 'position' => 1, 'description' => 'Again', 'quantity' => '1.00', 'unit_price' => '1.00', 'line_total' => '1.00'])))
        ->toThrow(QueryException::class);
});

test('deleting the invoice removes its lines', function () {
    ($this->replaceLines)($this->threeLines);
    $other = ($this->makeLinesInvoice)();
    ($this->replaceLines)(($this->oneLine)('1', '5.00'), $other);

    expect(InvoicesTable::deleteInvoice($this->invoice))->toBeTrue();

    expect(DB::table('invoice_lines')->where('invoice_id', $this->invoice->id)->count())->toBe(0)
        ->and(DB::table('invoice_lines')->where('invoice_id', $other->id)->count())->toBe(1);
});

test('the factory builds consistent lines', function () {
    $lines = InvoiceLine::factory()->count(5)->sequence(...array_map(fn (int $position): array => ['position' => $position], range(1, 5)))->create(['invoice_id' => $this->invoice->id]);

    expect($lines->pluck('organization_id')->unique()->all())->toBe([$this->org->id])
        ->and($this->invoice->fresh()->amount)->toBe('100.00');
});

test('a description is trimmed of unicode spaces and control characters', function () {
    ($this->replaceLines)([['description' => " Work\u{00A0}\x01", 'quantity' => '1', 'unit_price' => '10.00']]);

    expect($this->invoice->lines()->first()->description)->toBe('Work');
});

dataset('storeSingleLine statuses', [
    'draft' => [InvoiceStatus::Draft, '0.00'],
    'sent' => [InvoiceStatus::Sent, '0.00'],
    'partial' => [InvoiceStatus::Partial, '250.00'],
    'paid' => [InvoiceStatus::Paid, '1250.50'],
    'overdue' => [InvoiceStatus::Overdue, '0.00'],
    'cancelled' => [InvoiceStatus::Cancelled, '0.00'],
]);

test('storeSingleLine gives an invoice without lines the line displayLines shows, whatever its status', function (InvoiceStatus $status, string $paid) {
    $deal = Deal::factory()->create(['organization_id' => $this->org->id, 'title' => 'Website Redesign']);
    $invoice = ($this->makeLinesInvoice)($status, '1250.50', [
        'invoice_number' => 'INV-2026-0100',
        'amount_paid' => $paid,
        'deal_id' => $deal->id,
        'paid_at' => $status === InvoiceStatus::Paid ? '2026-02-20' : null,
    ]);
    $before = DB::table('invoices')->where('id', $invoice->id)->first();
    $shown = $invoice->displayLines()->map(fn (InvoiceLine $line): array => [$line->description, $line->quantity, $line->unit_price, $line->line_total])->all();
    Carbon::setTestNow('2026-02-22 09:00:00');

    expect(app(InvoiceLines::class)->storeSingleLine($invoice))->toBeTrue();

    $stored = DB::table('invoice_lines')->where('invoice_id', $invoice->id)->get();

    expect($stored)->toHaveCount(1)
        ->and($stored->first()->position)->toBe(1)
        ->and($stored->first()->description)->toBe('Website Redesign')
        ->and($stored->first()->quantity)->toBe('1.00')
        ->and($stored->first()->unit_price)->toBe('1250.50')
        ->and($stored->first()->line_total)->toBe('1250.50')
        ->and($stored->first()->organization_id)->toBe($invoice->organization_id)
        ->and(InvoiceLine::query()->where('invoice_id', $invoice->id)->get()->map(fn (InvoiceLine $line): array => [$line->description, $line->quantity, $line->unit_price, $line->line_total])->all())->toBe($shown)
        ->and(DB::table('invoices')->where('id', $invoice->id)->first())->toEqual($before);
})->with('storeSingleLine statuses');

test('storeSingleLine names the line after the invoice when there is no deal', function () {
    $invoice = ($this->makeLinesInvoice)(InvoiceStatus::Sent, '80.00', ['invoice_number' => 'INV-2026-0101']);

    app(InvoiceLines::class)->storeSingleLine($invoice);

    expect($invoice->lines()->sole()->description)->toBe('Invoice INV-2026-0101');
});

test('storeSingleLine allows a zero amount', function () {
    $invoice = ($this->makeLinesInvoice)(InvoiceStatus::Sent, '0.00');

    expect(app(InvoiceLines::class)->storeSingleLine($invoice))->toBeTrue();

    $line = $invoice->lines()->sole();

    expect($line->unit_price)->toBe('0.00')->and($line->line_total)->toBe('0.00');
});

test('storeSingleLine leaves an invoice that has lines alone', function () {
    $invoice = ($this->makeLinesInvoice)();
    ($this->replaceLines)([
        ['description' => 'One', 'quantity' => '1', 'unit_price' => '5.00'],
        ['description' => 'Two', 'quantity' => '2', 'unit_price' => '3.00'],
    ], $invoice);
    $ids = $invoice->lines()->pluck('id')->all();

    expect(app(InvoiceLines::class)->storeSingleLine($invoice))->toBeFalse()
        ->and($invoice->lines()->pluck('id')->all())->toBe($ids)
        ->and($invoice->fresh()->amount)->toBe('11.00');
});

test('storeSingleLine stores nothing the second time', function () {
    $invoice = ($this->makeLinesInvoice)(InvoiceStatus::Sent);
    $service = app(InvoiceLines::class);

    expect($service->storeSingleLine($invoice))->toBeTrue()
        ->and($service->storeSingleLine($invoice))->toBeFalse()
        ->and($invoice->lines()->count())->toBe(1);
});

test('storeSingleLine refuses a negative amount with a message, never a database error', function () {
    $invoice = ($this->makeLinesInvoice)(InvoiceStatus::Sent, '-10.00');

    expect(fn () => app(InvoiceLines::class)->storeSingleLine($invoice))
        ->toThrow(InvoiceLinesRefused::class, 'The amount is below 0.');

    expect(DB::table('invoice_lines')->where('invoice_id', $invoice->id)->count())->toBe(0);
});

test('storeSingleLine locks the invoice row', function () {
    $invoice = ($this->makeLinesInvoice)(InvoiceStatus::Sent);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    app(InvoiceLines::class)->storeSingleLine($invoice);

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "invoices"') && str_contains($sql, 'for update')))->toBeTrue();
});

test('storeSingleLine does not reach an invoice of another organization', function () {
    $other = Organization::factory()->create();
    $foreign = Invoice::factory()->create([
        'organization_id' => $other->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $other->id])->id,
        'amount' => '200.00',
        'amount_paid' => 0,
        'status' => InvoiceStatus::Sent,
    ]);

    expect(fn () => app(InvoiceLines::class)->storeSingleLine($foreign))->toThrow(ModelNotFoundException::class);

    expect(DB::table('invoice_lines')->where('invoice_id', $foreign->id)->count())->toBe(0);
});

test('storeSingleLine refreshes the lines the invoice had loaded', function () {
    $invoice = ($this->makeLinesInvoice)(InvoiceStatus::Sent, '30.00');
    expect($invoice->lines)->toHaveCount(0);

    app(InvoiceLines::class)->storeSingleLine($invoice);

    expect($invoice->lines)->toHaveCount(1);
});
