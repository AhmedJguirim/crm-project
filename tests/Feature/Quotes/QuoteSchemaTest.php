<?php

use App\Enums\Currency;
use App\Enums\QuoteStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->acme = Organization::factory()->create();
    $this->globex = Organization::factory()->create();

    $this->allQuotes = fn (): int => DB::table('quotes')->count();

    $this->acmeInvoice = fn (): Invoice => Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->acme->id])->id,
    ]);
});

test('a quote billed to nobody is refused by the database', function () {
    $before = ($this->allQuotes)();

    expect(fn () => DB::transaction(fn () => DB::table('quotes')->insert([
        'organization_id' => $this->acme->id,
        'contact_id' => null,
        'company_id' => null,
        'quote_number' => 'Q-2026-001',
        'status' => QuoteStatus::Draft->value,
        'currency' => 'USD',
        'issued_at' => '2026-06-15',
        'valid_until' => '2026-07-15',
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toThrow(QueryException::class, 'quotes_billed_party_check');

    expect(($this->allQuotes)())->toBe($before);
});

test('a quote billed to a company alone is accepted', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);

    $quote = Quote::factory()->billedToCompany($company)->create();

    expect($quote->contact_id)->toBeNull()->and($quote->company_id)->toBe($company->id);
});

test('the quote CHECK constraints refuse bad rows', function (array $attributes, string $constraint) {
    $before = ($this->allQuotes)();

    if (($attributes['converted'] ?? false) === true) {
        $attributes = ['converted_invoice_id' => ($this->acmeInvoice)()->id, 'converted_at' => null];
    }

    expect(fn () => DB::transaction(fn () => Quote::factory()->create([
        'organization_id' => $this->acme->id,
        ...$attributes,
    ])))->toThrow(QueryException::class, $constraint);

    expect(($this->allQuotes)())->toBe($before);
})->with([
    'valid until before issued' => [['issued_at' => '2026-06-15', 'valid_until' => '2026-06-14'], 'quotes_valid_until_check'],
    'negative amount' => [['amount' => '-0.01'], 'quotes_amount_not_negative_check'],
    'negative tax total' => [['tax_total' => '-0.01'], 'quotes_tax_total_not_negative_check'],
    'default tax rate above 100' => [['default_tax_rate' => '100.01'], 'quotes_default_tax_rate_range_check'],
    'negative default tax rate' => [['default_tax_rate' => '-0.01'], 'quotes_default_tax_rate_range_check'],
    'converted without a date' => [['converted' => true], 'quotes_converted_check'],
]);

test('the quote CHECK constraints accept their edges', function () {
    $quote = Quote::factory()->create([
        'organization_id' => $this->acme->id,
        'issued_at' => '2026-06-15',
        'valid_until' => '2026-06-15',
        'amount' => '0.00',
        'default_tax_rate' => '100.00',
    ]);

    expect($quote->exists)->toBeTrue();
});

test('the quote line CHECK constraints refuse bad rows', function (array $attributes, string $constraint) {
    $quote = Quote::factory()->create(['organization_id' => $this->acme->id]);
    $before = DB::table('quote_lines')->count();

    expect(fn () => DB::transaction(fn () => QuoteLine::factory()->create(['quote_id' => $quote->id, ...$attributes])))
        ->toThrow(QueryException::class, $constraint);

    expect(DB::table('quote_lines')->count())->toBe($before);
})->with([
    'zero quantity' => [['quantity' => '0.00', 'unit_price' => '10.00', 'line_total' => '0.00'], 'quote_lines_quantity_positive_check'],
    'negative unit price' => [['quantity' => '1.00', 'unit_price' => '-1.00', 'line_total' => '-1.00'], 'quote_lines_unit_price_not_negative_check'],
    'position zero' => [['position' => 0], 'quote_lines_position_positive_check'],
    'wrong line total' => [['quantity' => '2.00', 'unit_price' => '10.00', 'line_total' => '19.99'], 'quote_lines_line_total_check'],
    'tax rate above 100' => [['quantity' => '1.00', 'unit_price' => '100.00', 'line_total' => '100.00', 'tax_rate' => '100.01', 'line_tax' => '100.01'], 'quote_lines_tax_rate_range_check'],
    'wrong line tax' => [['quantity' => '1.00', 'unit_price' => '100.00', 'line_total' => '100.00', 'tax_rate' => '19.00', 'line_tax' => '19.01'], 'quote_lines_line_tax_check'],
]);

test('a taxed quote line with a consistent tax is accepted', function () {
    $quote = Quote::factory()->create(['organization_id' => $this->acme->id]);

    $line = QuoteLine::factory()->create([
        'quote_id' => $quote->id,
        'quantity' => '1.00',
        'unit_price' => '100.00',
        'line_total' => '100.00',
        'tax_rate' => '19.00',
        'line_tax' => '19.00',
    ]);

    expect($line->fresh()->line_tax)->toBe('19.00')->and($line->displayTaxRate())->toBe('19%')->and($line->displayQuantity())->toBe('1');
});

test('a position is unique within a quote', function () {
    $quote = Quote::factory()->create(['organization_id' => $this->acme->id]);
    QuoteLine::factory()->create(['quote_id' => $quote->id, 'position' => 1]);

    expect(fn () => DB::transaction(fn () => QuoteLine::factory()->create(['quote_id' => $quote->id, 'position' => 1])))
        ->toThrow(UniqueConstraintViolationException::class);

    expect(DB::table('quote_lines')->where('quote_id', $quote->id)->count())->toBe(1);
});

test('the quote number is unique per organization, not across organizations', function () {
    Quote::factory()->create(['organization_id' => $this->acme->id, 'quote_number' => 'Q-2026-001']);

    expect(fn () => DB::transaction(fn () => Quote::factory()->create(['organization_id' => $this->acme->id, 'quote_number' => 'Q-2026-001'])))
        ->toThrow(UniqueConstraintViolationException::class);

    Quote::factory()->create(['organization_id' => $this->globex->id, 'quote_number' => 'Q-2026-001']);

    expect(($this->allQuotes)())->toBe(2);
});

test('a converted invoice belongs to one quote only', function () {
    $invoice = ($this->acmeInvoice)();
    Quote::factory()->create(['organization_id' => $this->acme->id, 'converted_invoice_id' => $invoice->id, 'converted_at' => now()]);
    $other = Quote::factory()->create(['organization_id' => $this->acme->id]);

    expect(fn () => DB::transaction(fn () => DB::table('quotes')->where('id', $other->id)->update(['converted_invoice_id' => $invoice->id, 'converted_at' => now()])))
        ->toThrow(UniqueConstraintViolationException::class);

    expect($other->fresh()->converted_invoice_id)->toBeNull();
});

test('deleting a quote deletes its lines and keeps its converted invoice', function () {
    $invoice = ($this->acmeInvoice)();
    $quote = Quote::factory()->create(['organization_id' => $this->acme->id, 'converted_invoice_id' => $invoice->id, 'converted_at' => now()]);
    QuoteLine::factory()->create(['quote_id' => $quote->id, 'position' => 1]);
    QuoteLine::factory()->create(['quote_id' => $quote->id, 'position' => 2]);
    $other = Quote::factory()->create(['organization_id' => $this->acme->id]);
    QuoteLine::factory()->create(['quote_id' => $other->id]);

    $quote->delete();

    expect(DB::table('quote_lines')->where('quote_id', $quote->id)->count())->toBe(0)
        ->and(DB::table('quote_lines')->where('quote_id', $other->id)->count())->toBe(1)
        ->and(DB::table('invoices')->where('id', $invoice->id)->exists())->toBeTrue();
});

test('deleting the converted invoice keeps the quote converted', function () {
    $invoice = ($this->acmeInvoice)();
    $quote = Quote::factory()->create([
        'organization_id' => $this->acme->id,
        'converted_invoice_id' => $invoice->id,
        'converted_at' => '2026-06-15 10:00:00',
    ]);

    DB::table('invoices')->where('id', $invoice->id)->delete();

    $fresh = $quote->fresh();

    expect($fresh)->not->toBeNull()
        ->and($fresh->converted_invoice_id)->toBeNull()
        ->and($fresh->converted_at->toDateTimeString())->toBe('2026-06-15 10:00:00')
        ->and($fresh->isConverted())->toBeTrue();
});

test('a quote that was never converted is not converted', function () {
    expect(Quote::factory()->create(['organization_id' => $this->acme->id])->fresh()->isConverted())->toBeFalse();
});

test('deleting the deal or the creator keeps the quote', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id]);
    $user = User::factory()->create();
    $quote = Quote::factory()->create(['organization_id' => $this->acme->id, 'deal_id' => $deal->id, 'created_by' => $user->id]);

    DB::table('deals')->where('id', $deal->id)->delete();

    expect($quote->fresh()->deal_id)->toBeNull()->and($quote->fresh()->created_by)->toBe($user->id);

    DB::table('users')->where('id', $user->id)->delete();

    expect($quote->fresh())->not->toBeNull()->and($quote->fresh()->created_by)->toBeNull();
});

test('a contact or a company with quotes cannot be hard deleted by itself', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    Quote::factory()->billedToCompany($company)->create();

    expect(fn () => DB::transaction(fn () => DB::table('companies')->where('id', $company->id)->delete()))
        ->toThrow(QueryException::class);

    expect(($this->allQuotes)())->toBe(1);
});

test('server-only columns are not mass assignable', function () {
    $invoice = ($this->acmeInvoice)();
    $contact = Contact::factory()->create(['organization_id' => $this->acme->id]);

    $quote = Quote::create([
        'organization_id' => $this->acme->id,
        'contact_id' => $contact->id,
        'quote_number' => 'Q-2026-001',
        'status' => QuoteStatus::Draft,
        'currency' => Currency::Usd,
        'issued_at' => '2026-06-15',
        'valid_until' => '2026-07-15',
        'amount' => '999.00',
        'tax_total' => '5.00',
        'converted_invoice_id' => $invoice->id,
        'converted_at' => now(),
    ]);

    $fresh = $quote->fresh();

    expect($fresh->amount)->toBe('0.00')
        ->and($fresh->tax_total)->toBe('0.00')
        ->and($fresh->converted_invoice_id)->toBeNull()
        ->and($fresh->converted_at)->toBeNull();
});

test('subtotal is amount minus tax in cents', function () {
    $quote = Quote::factory()->make(['amount' => '119.00', 'tax_total' => '19.00']);

    expect($quote->subtotal())->toBe('100.00')
        ->and(Quote::factory()->make(['amount' => '0.30', 'tax_total' => '0.10'])->subtotal())->toBe('0.20');
});

test('lines come back in position order', function () {
    $quote = Quote::factory()->create(['organization_id' => $this->acme->id]);
    QuoteLine::factory()->create(['quote_id' => $quote->id, 'position' => 2]);
    QuoteLine::factory()->create(['quote_id' => $quote->id, 'position' => 1]);

    app(TenantContext::class)->run($this->acme->id, fn () => expect($quote->lines()->pluck('position')->all())->toBe([1, 2]));
});

test('the casts and relations read back', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $user = User::factory()->create();
    $quote = Quote::factory()->billedToCompany($company, true)->create(['created_by' => $user->id]);

    app(TenantContext::class)->run($this->acme->id, function () use ($quote, $company, $user) {
        $fresh = Quote::query()->find($quote->id);

        expect($fresh->status)->toBe(QuoteStatus::Draft)
            ->and($fresh->currency)->toBe(Currency::Usd)
            ->and($fresh->company->is($company))->toBeTrue()
            ->and($fresh->contact->organization_id)->toBe($this->acme->id)
            ->and($fresh->creator->is($user))->toBeTrue()
            ->and($fresh->issued_at->toDateString())->toBe(today()->toDateString())
            ->and($fresh->valid_until->toDateString())->toBe(today()->addDays(30)->toDateString());
    });
});

test('a deleted contact is still read on its quote', function () {
    $quote = Quote::factory()->create(['organization_id' => $this->acme->id]);
    Contact::query()->forOrganization($this->acme->id)->findOrFail($quote->contact_id)->delete();

    app(TenantContext::class)->run($this->acme->id, fn () => expect(Quote::query()->find($quote->id)->contact)->not->toBeNull());
});

test('the status enum has the five decided cases', function () {
    expect(array_map(fn (QuoteStatus $status): string => $status->value, QuoteStatus::cases()))
        ->toBe(['draft', 'sent', 'accepted', 'declined', 'expired'])
        ->and(QuoteStatus::Accepted->getLabel())->toBe('Accepted')
        ->and(QuoteStatus::Expired->getColor())->toBe('warning');
});

test('hostile: another organization quote is invisible', function () {
    $quote = Quote::factory()->create(['organization_id' => $this->globex->id]);
    QuoteLine::factory()->create(['quote_id' => $quote->id]);

    app(TenantContext::class)->run($this->acme->id, function () use ($quote) {
        expect(Quote::query()->find($quote->id))->toBeNull()
            ->and(QuoteLine::query()->where('quote_id', $quote->id)->count())->toBe(0)
            ->and(Quote::query()->count())->toBe(0);
    });

    app(TenantContext::class)->run($this->globex->id, function () use ($quote) {
        expect(Quote::query()->find($quote->id))->not->toBeNull()
            ->and(QuoteLine::query()->count())->toBe(1);
    });
});

test('hostile: no tenant context sees no quote', function () {
    $quote = Quote::factory()->create(['organization_id' => $this->acme->id]);
    Quote::factory()->create(['organization_id' => $this->globex->id]);
    QuoteLine::factory()->create(['quote_id' => $quote->id]);

    expect(Quote::query()->count())->toBe(0)
        ->and(QuoteLine::query()->count())->toBe(0)
        ->and(Quote::query()->withoutGlobalScope('organization')->count())->toBe(2);
});
