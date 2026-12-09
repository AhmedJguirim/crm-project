<?php

namespace App\Jobs;

use App\Enums\ExportFormat;
use App\Jobs\Concerns\DeliversExport;
use App\Jobs\Contracts\HasImportExportSlot;
use App\Models\Organization;
use App\Models\Quote;
use App\Services\QuoteExportWriter;
use Generator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;

/**
 * Writes the given quotes to a spreadsheet and tells the user when it is ready to download.
 *
 * It runs on the `exports` queue of the long-running connection (a Horizon supervisor listens there, with a timeout
 * above the one of this job) and reads the quotes 500 at a time, in the order of the given ids.
 */
class ExportQuotesJob implements HasImportExportSlot, ShouldQueue
{
    use DeliversExport;
    use Queueable;

    private const CHUNK_SIZE = 500;

    /**
     * @param  array<int, int>  $quoteIds  In the order of the file.
     * @param  string  $format  A value of {@see ExportFormat}.
     * @param  string  $downloadName  The file name the user gets, with its extension.
     */
    public function __construct(
        private readonly array $quoteIds,
        private readonly int $organizationId,
        private readonly int $userId,
        private readonly string $format,
        private readonly string $downloadName,
    ) {
        $this->prepareExportQueue();
    }

    protected function exportFilePrefix(): string
    {
        return 'quotes';
    }

    protected function exportNoun(): string
    {
        return 'quote';
    }

    protected function writeExport(string $temporaryPath, ExportFormat $format): int
    {
        $organization = Organization::find($this->organizationId);

        $writer = new QuoteExportWriter(Organization::validTimezoneOrUtc($organization?->timezone));

        return $writer->write($temporaryPath, $format, $this->chunks());
    }

    /**
     * The quotes of the export, one chunk at a time, in the order of the ids. A quote that was deleted, or that
     * belongs to another organization, is skipped.
     *
     * @return Generator<int, Collection<int, Quote>>
     */
    private function chunks(): Generator
    {
        $positions = array_flip($this->quoteIds);

        foreach (array_chunk($this->quoteIds, self::CHUNK_SIZE) as $ids) {
            yield Quote::query()
                ->forOrganization($this->organizationId)
                ->with(['contact', 'company', 'deal', 'creator', 'convertedInvoice'])
                ->whereIn('id', $ids)
                ->get()
                ->sortBy(fn (Quote $quote): int => $positions[$quote->getKey()])
                ->values();
        }
    }
}
