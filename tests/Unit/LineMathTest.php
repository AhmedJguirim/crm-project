<?php

use App\Exceptions\LinesRefused;
use App\Models\QuoteLine;
use App\Support\LineMath;

function lineMathLine(string $quantity, string $unitPrice, ?string $rate = null): array
{
    return ['description' => 'Item', 'quantity' => $quantity, 'unit_price' => $unitPrice, ...($rate === null ? [] : ['tax_rate' => $rate])];
}

function lineMathRefusal(array $lines, string $document): ?LinesRefused
{
    try {
        LineMath::computeRows($lines, $document, '€99,999,999.99');
    } catch (LinesRefused $exception) {
        return $exception;
    }

    return null;
}

test('computeRows rounds per line and previewTotals agrees', function (array $lines, array $totals, array $taxes, array $preview) {
    $rows = LineMath::computeRows($lines, 'invoice', '$99,999,999.99');

    expect(array_column($rows, 'total'))->toBe($totals)
        ->and(array_column($rows, 'tax'))->toBe($taxes)
        ->and(LineMath::previewTotals($lines))->toBe($preview);
})->with([
    '3 x 33.33 @ 19' => [[lineMathLine('3', '33.33', '19')], [9999], [1900], ['subtotal' => 9999, 'tax' => 1900, 'total' => 11899]],
    'half-cent up' => [[lineMathLine('0.5', '0.05', '20')], [3], [1], ['subtotal' => 3, 'tax' => 1, 'total' => 4]],
    'tax 0.4 cent down' => [[lineMathLine('1', '0.04', '10')], [4], [0], ['subtotal' => 4, 'tax' => 0, 'total' => 4]],
    'tax 0.5 cent up' => [[lineMathLine('1', '0.05', '10')], [5], [1], ['subtotal' => 5, 'tax' => 1, 'total' => 6]],
    'three lines' => [
        [lineMathLine('2.5', '19.99', '7.5'), lineMathLine('1', '100.00', '0'), lineMathLine('1.25', '8.10')],
        [4998, 10000, 1013], [375, 0, 0],
        ['subtotal' => 16011, 'tax' => 375, 'total' => 16386],
    ],
]);

test('the document name is in the three document messages and never in line messages', function (array $lines, string $document, string $message) {
    expect(lineMathRefusal($lines, $document)?->getMessage())->toBe($message);
})->with([
    'invoice empty' => [[], 'invoice', 'An invoice needs at least one line.'],
    'quote empty' => [[], 'quote', 'A quote needs at least one line.'],
    'quote 101 lines' => [array_fill(0, 101, lineMathLine('1', '1.00')), 'quote', 'A quote can have at most 100 lines.'],
    'invoice 101 lines' => [array_fill(0, 101, lineMathLine('1', '1.00')), 'invoice', 'An invoice can have at most 100 lines.'],
    'quote total' => [[lineMathLine('1', '60000000.00'), lineMathLine('1', '60000000.00')], 'quote', "The quote total can't be more than €99,999,999.99."],
    'invoice total' => [[lineMathLine('1', '60000000.00'), lineMathLine('1', '60000000.00')], 'invoice', "The invoice total can't be more than €99,999,999.99."],
    'quote quantity' => [[lineMathLine('1', '10.00'), lineMathLine('1.234', '10.00')], 'quote', 'The quantity of line 2 must be a number above 0 with at most 2 decimals.'],
    'quote line total' => [[lineMathLine('99999999.99', '99999999.99')], 'quote', "The total of line 1 can't be more than €99,999,999.99."],
    'quote tax rate' => [[lineMathLine('1', '10.00', '100.01')], 'quote', 'The tax rate of line 1 must be a number from 0 to 100 with at most 2 decimals.'],
    'quote junk line' => [['junk'], 'quote', 'Line 1 needs a description, a quantity and a unit price.'],
    'quote no description' => [[['description' => '  ', 'quantity' => '1', 'unit_price' => '1.00']], 'quote', 'Line 1 needs a description.'],
    'quote long description' => [[['description' => str_repeat('a', 256), 'quantity' => '1', 'unit_price' => '1.00']], 'quote', "The description of line 1 can't be longer than 255 characters."],
    'quote negative price' => [[lineMathLine('1', '-5.00')], 'quote', 'The unit price of line 1 must be a number of 0 or more with at most 2 decimals.'],
]);

test('an unknown document is a programmer error', function () {
    LineMath::computeRows([lineMathLine('1', '1.00')], 'order', '$1');
})->throws(UnhandledMatchError::class);

test('exactly 100 lines are accepted', function () {
    expect(LineMath::computeRows(array_fill(0, 100, lineMathLine('1', '1.00')), 'quote', '$99,999,999.99'))->toHaveCount(100);
});

test('the total limit is inclusive', function () {
    $rows = LineMath::computeRows([lineMathLine('1', '99999999.99')], 'quote', '$99,999,999.99');

    expect($rows[0]['total'])->toBe(LineMath::MAX_CENTS)
        ->and(lineMathRefusal([lineMathLine('1', '99999999.99'), lineMathLine('1', '0.01')], 'quote')?->getMessage())->toBe("The quote total can't be more than €99,999,999.99.");
});

test('previewLineCents edges', function () {
    expect(LineMath::previewLineCents('99999999.99', '1'))->toBe(9999999999)
        ->and(LineMath::previewLineCents('10000000', '10'))->toBeNull()
        ->and(LineMath::previewLineCents('1.234', '10'))->toBeNull()
        ->and(LineMath::previewLineCents(1, '10'))->toBeNull()
        ->and(LineMath::previewLineCents('0', '10'))->toBeNull()
        ->and(LineMath::previewLineCents('1', '0'))->toBe(0)
        ->and(LineMath::previewLineCents("1\n", '10'))->toBeNull()
        ->and(LineMath::previewLineCents('1', "10\n"))->toBeNull()
        ->and(lineMathRefusal([lineMathLine('1', '10.00', "10\n")], 'quote')?->getMessage())->toBe('The tax rate of line 1 must be a number from 0 to 100 with at most 2 decimals.');
});

test('previewTotals ignores junk', function () {
    expect(LineMath::previewTotals(['junk', lineMathLine('1', '10.00', '10')]))->toBe(['subtotal' => 1000, 'tax' => 100, 'total' => 1100])
        ->and(LineMath::previewTotals([lineMathLine('1', '10.00', '100.01')]))->toBe(['subtotal' => 1000, 'tax' => 0, 'total' => 1000])
        ->and(LineMath::previewTotals([]))->toBe(['subtotal' => 0, 'tax' => 0, 'total' => 0]);
});

test('decimal formats hundredths', function () {
    expect(LineMath::decimal(9999999999))->toBe('99999999.99')
        ->and(LineMath::decimal(3))->toBe('0.03')
        ->and(LineMath::decimal(0))->toBe('0.00');
});

function lineMathTaxedLine(string $rate, string $tax): QuoteLine
{
    return new QuoteLine(['tax_rate' => $rate, 'line_tax' => $tax]);
}

test('taxBreakdown groups the line taxes by rate, lowest first, and skips untaxed lines', function () {
    expect(LineMath::taxBreakdown([]))->toBe([])
        ->and(LineMath::taxBreakdown([lineMathTaxedLine('0.00', '0.00')]))->toBe([])
        ->and(LineMath::taxBreakdown([
            lineMathTaxedLine('20.00', '20.00'),
            lineMathTaxedLine('5.50', '1.38'),
            lineMathTaxedLine('0.00', '0.00'),
            lineMathTaxedLine('5.50', '1.37'),
        ]))->toBe([['rate' => '5.5%', 'tax' => '2.75'], ['rate' => '20%', 'tax' => '20.00']]);
});
