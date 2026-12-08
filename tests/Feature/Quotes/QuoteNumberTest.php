<?php

use App\Models\Invoice;
use App\Models\InvoiceSequence;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\QuoteSequence;
use App\Services\Invoices\InvoiceNumbers;
use App\Services\Quotes\QuoteNumbers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-06-15 10:00:00', 'UTC'));

    $this->org = Organization::factory()->create(['timezone' => 'UTC']);

    $this->existing = fn (string $number, ?Organization $organization = null): Quote => Quote::factory()->create([
        'organization_id' => ($organization ?? $this->org)->id,
        'quote_number' => $number,
    ]);

    $this->createQuote = fn (?Organization $organization = null): Quote => QuoteNumbers::withNextNumber(
        $organization ?? $this->org,
        fn (string $number): Quote => Quote::factory()->create([
            'organization_id' => ($organization ?? $this->org)->id,
            'quote_number' => $number,
        ]),
    );

    $this->counterOf = fn (Organization $organization, int $year = 2026): ?int => QuoteSequence::query()
        ->forOrganization($organization->id)
        ->where('year', $year)
        ->value('last_sequence');
});

test('the first quote of the year is number 001', function () {
    expect(($this->createQuote)()->quote_number)->toBe('Q-2026-001')
        ->and(($this->counterOf)($this->org))->toBe(1)
        ->and(QuoteSequence::query()->forOrganization($this->org->id)->count())->toBe(1);
});

test('the next number follows the highest sequence numerically', function (array $existing, string $expected) {
    foreach ($existing as $number) {
        ($this->existing)($number);
    }

    expect(($this->createQuote)()->quote_number)->toBe($expected);
})->with([
    'plain next' => [['Q-2026-004'], 'Q-2026-005'],
    'past 999' => [['Q-2026-999'], 'Q-2026-1000'],
    'after 1000' => [['Q-2026-999', 'Q-2026-1000'], 'Q-2026-1001'],
    'other year' => [['Q-2025-042'], 'Q-2026-001'],
    'off pattern' => [['Q-EUR', 'Q-2026-ABC', 'Q-2026-12'], 'Q-2026-001'],
    'too long to cast' => [['Q-2026-'.str_repeat('9', 19)], 'Q-2026-001'],
    'longest cast-safe sequence' => [['Q-2026-'.str_repeat('1', 18)], 'Q-2026-111111111111111112'],
    'junk prefix keeps the digits out of the offset' => [['ABQ-2026-500'], 'Q-2026-001'],
    'only ends like a sequence' => [['XQ-2026-500', 'Q-2026-500X'], 'Q-2026-001'],
]);

test('the next number is above both the counter and the existing quotes', function (?int $counter, ?string $existing, string $expected) {
    if ($counter !== null) {
        QuoteSequence::factory()->create(['organization_id' => $this->org->id, 'year' => 2026, 'last_sequence' => $counter]);
    }

    if ($existing !== null) {
        ($this->existing)($existing);
    }

    expect(($this->createQuote)()->quote_number)->toBe($expected);
})->with([
    'counter above the quote' => [16, 'Q-2026-004', 'Q-2026-017'],
    'quote above the counter' => [3, 'Q-2026-009', 'Q-2026-010'],
    'counter alone grows past 999' => [999, null, 'Q-2026-1000'],
]);

test('invoice and quote counters are independent', function () {
    Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'invoice_number' => 'INV-2026-007',
    ]);
    InvoiceSequence::factory()->create(['organization_id' => $this->org->id, 'year' => 2026, 'last_sequence' => 7]);

    expect(($this->createQuote)()->quote_number)->toBe('Q-2026-001')
        ->and(InvoiceNumbers::preview($this->org))->toBe('INV-2026-008')
        ->and(InvoiceSequence::query()->forOrganization($this->org->id)->value('last_sequence'))->toBe(7);
});

test('a quote number does not move the invoice preview and the other way round', function () {
    ($this->existing)('Q-2026-020');

    expect(InvoiceNumbers::preview($this->org))->toBe('INV-2026-001')
        ->and(QuoteNumbers::preview($this->org))->toBe('Q-2026-021');
});

test('another organization quotes and counter are ignored', function () {
    $globex = Organization::factory()->create();
    ($this->existing)('Q-2026-050', $globex);
    QuoteSequence::factory()->create(['organization_id' => $globex->id, 'year' => 2026, 'last_sequence' => 60]);

    expect(($this->createQuote)()->quote_number)->toBe('Q-2026-001')
        ->and(QuoteNumbers::preview($globex))->toBe('Q-2026-061')
        ->and(($this->counterOf)($globex))->toBe(60)
        ->and(($this->counterOf)($this->org))->toBe(1);
});

test('the year is the organization local year', function () {
    $this->org->update(['timezone' => 'Pacific/Auckland']);
    $this->travelTo(Carbon::parse('2026-12-31 12:00:00', 'UTC'));
    ($this->existing)('Q-2026-007');

    expect(($this->createQuote)()->quote_number)->toBe('Q-2027-001')
        ->and(($this->counterOf)($this->org, 2027))->toBe(1)
        ->and(($this->counterOf)($this->org, 2026))->toBeNull();
});

test('a new local year starts its own counter', function () {
    $this->org->update(['timezone' => 'Africa/Tunis']);
    QuoteSequence::factory()->create(['organization_id' => $this->org->id, 'year' => 2026, 'last_sequence' => 40]);
    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC'));

    expect(($this->createQuote)()->quote_number)->toBe('Q-2027-001')
        ->and(($this->counterOf)($this->org, 2027))->toBe(1)
        ->and(($this->counterOf)($this->org, 2026))->toBe(40);
});

test('an unknown stored timezone falls back to UTC', function () {
    DB::table('organizations')->where('id', $this->org->id)->update(['timezone' => 'Mars/Olympus']);
    $this->travelTo(Carbon::parse('2026-12-31 12:00:00', 'UTC'));

    expect(QuoteNumbers::preview($this->org->refresh()))->toBe('Q-2026-001');
});

test('the preview never writes a counter', function () {
    expect(QuoteNumbers::preview($this->org))->toBe('Q-2026-001')
        ->and(QuoteNumbers::preview($this->org))->toBe('Q-2026-001')
        ->and(QuoteSequence::query()->withoutGlobalScopes()->count())->toBe(0);
});

test('deleting the last quote does not free its number', function () {
    expect(($this->createQuote)()->quote_number)->toBe('Q-2026-001');
    $second = ($this->createQuote)();
    expect($second->quote_number)->toBe('Q-2026-002');

    $second->delete();

    expect(($this->createQuote)()->quote_number)->toBe('Q-2026-003')
        ->and(($this->counterOf)($this->org))->toBe(3);
});

test('a create that throws leaves no gap and no counter row', function () {
    expect(fn () => QuoteNumbers::withNextNumber($this->org, fn (string $number): Quote => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class, 'boom');

    expect(Quote::query()->forOrganization($this->org->id)->count())->toBe(0)
        ->and(QuoteSequence::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(($this->createQuote)()->quote_number)->toBe('Q-2026-001');
});

test('a failed create does not move an existing counter', function () {
    QuoteSequence::factory()->create(['organization_id' => $this->org->id, 'year' => 2026, 'last_sequence' => 5]);

    expect(fn () => QuoteNumbers::withNextNumber($this->org, fn (string $number): Quote => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class);

    expect(($this->counterOf)($this->org))->toBe(5)
        ->and(($this->createQuote)()->quote_number)->toBe('Q-2026-006');
});

test('the lock is taken before the number is read', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = [$query->sql, $query->bindings];
    });

    ($this->createQuote)();

    $lock = collect($queries)->search(fn (array $q): bool => str_contains($q[0], 'pg_advisory_xact_lock')
        && $q[1] === ['quote-number:'.$this->org->id]);
    $read = collect($queries)->search(fn (array $q): bool => str_contains($q[0], 'substring(quote_number from 8)'));
    $counterRead = collect($queries)->search(fn (array $q): bool => str_contains($q[0], 'quote_sequences'));

    expect($lock)->not->toBeFalse()
        ->and($read)->not->toBeFalse()
        ->and($counterRead)->not->toBeFalse()
        ->and($lock)->toBeLessThan($read)
        ->and($lock)->toBeLessThan($counterRead);
});

test('the lock key is not the invoice lock key', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = [$query->sql, $query->bindings];
    });

    ($this->createQuote)();

    $invoiceLock = collect($queries)->search(fn (array $q): bool => $q[1] === ['invoice-number:'.$this->org->id]);

    expect($invoiceLock)->toBeFalse();
});

test('a hostile quote number cannot reach the regex or the cast', function () {
    ($this->existing)("Q-2026-1'; drop table quotes; --");
    ($this->existing)('Q-2026-١٢٣');

    expect(($this->createQuote)()->quote_number)->toBe('Q-2026-001')
        ->and(Quote::query()->forOrganization($this->org->id)->count())->toBe(3);
});
