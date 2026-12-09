<?php

namespace App\Services;

use App\Enums\ExportFormat;
use App\Models\Quote;
use App\Services\Exports\ExportCells;
use App\Services\Exports\ExportFileWriter;
use App\Services\Imports\ImportCellParser;
use App\Support\LocalTime;

/**
 * Writes quotes to a spreadsheet: ids and related ids with readable names, timestamps in the organization timezone
 * (named in their header). Formula safety is that of {@see ExportCells}.
 */
class QuoteExportWriter
{
    /** The columns in file order; the three timestamp columns get the timezone appended to their header. */
    public const COLUMNS = [
        'id',
        'number',
        'status',
        'currency',
        'subtotal',
        'tax',
        'amount',
        'issued on',
        'valid until',
        'contact id',
        'contact',
        'contact email',
        'deal id',
        'deal',
        'company id',
        'company',
        'created by',
        'converted invoice id',
        'converted invoice',
        'converted at',
        'notes',
        'tax exempt note',
        'created at',
        'updated at',
    ];

    private const TIMESTAMP_COLUMNS = ['converted at', 'created at', 'updated at'];

    private const TIMESTAMP_FORMAT = 'd-m-Y H:i';

    /**
     * @param  string  $timezone  A valid timezone identifier: the timezone of the organization.
     */
    public function __construct(private readonly string $timezone) {}

    /** @return array<int, string> */
    public function headers(ExportFormat $format = ExportFormat::Xlsx): array
    {
        return ExportCells::headers(
            array_map(
                fn (string $column): string => in_array($column, self::TIMESTAMP_COLUMNS, true) ? "{$column} ({$this->timezone})" : $column,
                self::COLUMNS,
            ),
            $format,
        );
    }

    /**
     * The cells of one quote, in the order of `headers()`. The quote needs its `contact`, `company` (deleted ones too),
     * `deal`, `creator` and `convertedInvoice` relations loaded. A quote whose deal or converted invoice no longer exists
     * has empty cells for it.
     *
     * @return array<int, string|int|float>
     */
    public function row(Quote $quote, ExportFormat $format): array
    {
        return ExportCells::row([
            (int) $quote->id,
            (string) $quote->quote_number,
            (string) $quote->status?->getLabel(),
            (string) $quote->currency->value,
            ExportCells::money($quote->subtotal(), $format),
            ExportCells::money($quote->tax_total, $format),
            ExportCells::money($quote->amount, $format),
            (string) $quote->issued_at?->format(ImportCellParser::DATE_FORMAT),
            (string) $quote->valid_until?->format(ImportCellParser::DATE_FORMAT),
            $quote->contact_id === null ? '' : (int) $quote->contact_id,
            (string) $quote->contact?->name,
            (string) $quote->contact?->email,
            $quote->deal === null ? '' : (int) $quote->deal_id,
            (string) $quote->deal?->title,
            $quote->company_id === null ? '' : (int) $quote->company_id,
            (string) $quote->company?->name,
            (string) $quote->creator?->email,
            $quote->convertedInvoice === null ? '' : (int) $quote->converted_invoice_id,
            (string) $quote->convertedInvoice?->invoice_number,
            (string) LocalTime::format($quote->converted_at, self::TIMESTAMP_FORMAT, $this->timezone),
            (string) $quote->notes,
            (string) $quote->tax_exempt_note,
            (string) LocalTime::format($quote->created_at, self::TIMESTAMP_FORMAT, $this->timezone),
            (string) LocalTime::format($quote->updated_at, self::TIMESTAMP_FORMAT, $this->timezone),
        ], $format);
    }

    /**
     * Writes the header and the quotes of every chunk to the file; the type comes from its extension.
     *
     * @param  iterable<int, iterable<int, Quote>>  $chunks  Quotes with the relations `row()` needs.
     * @return int The number of quotes written.
     */
    public function write(string $path, ExportFormat $format, iterable $chunks): int
    {
        return ExportFileWriter::write(
            $path,
            $this->headers($format),
            $chunks,
            fn (Quote $quote): array => $this->row($quote, $format),
        );
    }
}
