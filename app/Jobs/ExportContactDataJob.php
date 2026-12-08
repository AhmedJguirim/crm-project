<?php

namespace App\Jobs;

use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Jobs\Concerns\DeliversExport;
use App\Jobs\Contracts\HasImportExportSlot;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Organization;
use App\Services\Contacts\ContactDataExportWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Writes everything held about one contact (see {@see ContactDataExportWriter}) to a file, an .xlsx or a ZIP of CSV
 * files, and tells the user when it is ready to download (FEAT-218).
 *
 * It runs on the `exports` queue of the long-running connection (a Horizon supervisor listens there, with a timeout
 * above the one of this job). A contact that no longer exists in the organization fails the job, so the user gets the
 * "Export failed" notification and the slot is freed.
 */
class ExportContactDataJob implements HasImportExportSlot, ShouldQueue
{
    use DeliversExport;
    use Queueable;

    /**
     * @param  array<int, int>  $contactIds  The one contact of the export.
     * @param  string  $format  A value of {@see ExportFormat}.
     * @param  string  $downloadName  The file name the user gets, with its extension.
     */
    public function __construct(
        private readonly array $contactIds,
        private readonly int $organizationId,
        private readonly int $userId,
        private readonly string $format,
        private readonly string $downloadName,
    ) {
        $this->prepareExportQueue();
    }

    protected function exportFilePrefix(): string
    {
        return 'contactdata';
    }

    protected function exportNoun(): string
    {
        return 'contact';
    }

    protected function exportFileExtension(ExportFormat $format): string
    {
        return $format === ExportFormat::Csv ? 'zip' : $format->value;
    }

    protected function writeExport(string $temporaryPath, ExportFormat $format): int
    {
        $contact = Contact::withTrashed()
            ->forOrganization($this->organizationId)
            ->with(['tags', 'companies', 'owner'])
            ->find($this->contactIds[0] ?? 0);

        if ($contact === null) {
            throw new RuntimeException('The contact of the export no longer exists.');
        }

        $organization = Organization::find($this->organizationId);

        $writer = new ContactDataExportWriter(
            Organization::validTimezoneOrUtc($organization?->timezone),
            $organization?->currencyCode() ?? Currency::Usd->value,
            CustomField::forOrganization($this->organizationId)->orderBy('order')->get(),
        );

        return $writer->write($temporaryPath, $format, $contact);
    }
}
