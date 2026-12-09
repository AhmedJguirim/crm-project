<?php

use App\Enums\QuoteStatus;
use App\Exceptions\LinesRefused;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Models\User;
use App\Services\Quotes\QuoteLines;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 10:00:00');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->quote = Quote::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'quote_number' => 'Q-2026-001',
        'amount' => '100.00',
    ]);
    app(QuoteLines::class)->replace($this->quote, [['description' => 'A', 'quantity' => '1', 'unit_price' => '100.00']]);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('replace stores the lines, the totals and the organization of the quote', function () {
    app(QuoteLines::class)->replace($this->quote, [['description' => 'Audit', 'quantity' => '2', 'unit_price' => '500.00', 'tax_rate' => '19']]);

    $lines = $this->quote->fresh()->lines;

    expect($lines)->toHaveCount(1)
        ->and($lines->first()->organization_id)->toBe($this->org->id)
        ->and($lines->first()->position)->toBe(1)
        ->and($lines->first()->line_total)->toBe('1000.00')
        ->and($lines->first()->line_tax)->toBe('190.00')
        ->and($this->quote->amount)->toBe('1190.00')
        ->and($this->quote->tax_total)->toBe('190.00')
        ->and(DB::table('quotes')->where('id', $this->quote->id)->value('amount'))->toBe('1190.00')
        ->and(QuoteLine::query()->count())->toBe(1);
});

test('replace refuses and writes nothing', function (array $lines, QuoteStatus $status, string $message) {
    $this->quote->forceFill(['status' => $status])->save();

    expect(fn () => app(QuoteLines::class)->replace($this->quote, $lines))->toThrow(LinesRefused::class, $message);

    expect($this->quote->fresh()->amount)->toBe('100.00')
        ->and($this->quote->lines()->pluck('description')->all())->toBe(['A']);
})->with([
    'sent' => [[['description' => 'B', 'quantity' => '1', 'unit_price' => '5']], QuoteStatus::Sent, "The lines can't change once the quote is sent."],
    'accepted' => [[['description' => 'B', 'quantity' => '1', 'unit_price' => '5']], QuoteStatus::Accepted, "The lines can't change once the quote is sent."],
    'no line' => [[], QuoteStatus::Draft, 'A quote needs at least one line.'],
    '101 lines' => [array_fill(0, 101, ['description' => 'B', 'quantity' => '1', 'unit_price' => '5']), QuoteStatus::Draft, 'A quote can have at most 100 lines.'],
    'over the limit' => [[['description' => 'Big', 'quantity' => '1', 'unit_price' => '99999999.99', 'tax_rate' => '10']], QuoteStatus::Draft, "The quote total can't be more than $99,999,999.99."],
]);

test('the status is read on the locked row, not on the object the caller holds', function () {
    $stale = Quote::query()->findOrFail($this->quote->id);
    DB::table('quotes')->where('id', $this->quote->id)->update(['status' => QuoteStatus::Sent->value]);

    expect(fn () => app(QuoteLines::class)->replace($stale, [['description' => 'B', 'quantity' => '1', 'unit_price' => '5']]))
        ->toThrow(LinesRefused::class, "The lines can't change once the quote is sent.");

    expect($this->quote->lines()->pluck('description')->all())->toBe(['A']);
});

test('the lock is taken before any line is deleted or inserted', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    app(QuoteLines::class)->replace($this->quote, [['description' => 'B', 'quantity' => '1', 'unit_price' => '5']]);

    $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "quotes"') && str_contains($sql, 'for update'));
    $write = collect($queries)->search(fn (string $sql): bool => str_contains($sql, '"quote_lines"') && (str_starts_with($sql, 'delete') || str_starts_with($sql, 'insert')));

    expect($lock)->not->toBeFalse()
        ->and($write)->not->toBeFalse()
        ->and($lock)->toBeLessThan($write);
});

test('a quote of another organization is not reachable', function () {
    $foreign = Quote::factory()->create(['organization_id' => Organization::factory()->create()->id]);

    expect(fn () => app(QuoteLines::class)->replace($foreign, [['description' => 'B', 'quantity' => '1', 'unit_price' => '5']]))
        ->toThrow(ModelNotFoundException::class);

    expect($foreign->fresh()->lines()->count())->toBe(0);
});
