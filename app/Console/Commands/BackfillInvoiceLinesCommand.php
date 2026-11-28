<?php

namespace App\Console\Commands;

use App\Exceptions\InvoiceLinesRefused;
use App\Models\Invoice;
use App\Models\Organization;
use App\Services\Invoices\InvoiceLines;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\Console\Formatter\OutputFormatter;

class BackfillInvoiceLinesCommand extends Command
{
    protected $signature = 'invoices:backfill-lines {--dry-run : Only count the invoices}';

    protected $description = 'Temporary (FEAT-164): give every invoice without lines one line built from its amount';

    /**
     * Stores, for every invoice without lines (soft-deleted organizations included), the one line `Invoice::displayLines()`
     * already shows, through `InvoiceLines::storeSingleLine()`. The invoices themselves are never changed. An invoice
     * with an amount below 0 is skipped and reported, and the command then fails. With `--dry-run` it only counts.
     * Run it only with the owner's permission, dry run first.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $lines = app(InvoiceLines::class);
        $stored = 0;
        $pending = 0;
        $negative = 0;
        $skipped = 0;

        Organization::query()->withTrashed()->orderBy('id')->each(function (Organization $organization) use ($dryRun, $lines, &$stored, &$pending, &$negative, &$skipped): void {
            app(TenantContext::class)->run($organization->getKey(), function () use ($organization, $dryRun, $lines, &$stored, &$pending, &$negative, &$skipped): void {
                Invoice::query()->whereDoesntHave('lines')->orderBy('id')->chunkById(500, function (Collection $invoices) use ($organization, $dryRun, $lines, &$stored, &$pending, &$negative, &$skipped): void {
                    foreach ($invoices as $invoice) {
                        if ($dryRun) {
                            $pending++;
                            $negative += str_starts_with((string) $invoice->amount, '-') ? 1 : 0;

                            continue;
                        }

                        try {
                            $stored += $lines->storeSingleLine($invoice) ? 1 : 0;
                        } catch (InvoiceLinesRefused $exception) {
                            $skipped++;
                            $this->warn("Skipped invoice {$this->plain($invoice->invoice_number)} of organization {$organization->getKey()}: {$exception->getMessage()}");
                        }
                    }
                });
            });
        });

        if ($dryRun) {
            $this->info("{$pending} invoices without lines would get one line.");

            if ($negative > 0) {
                $this->info("{$negative} of them have an amount below 0 and would be skipped.");
            }

            return self::SUCCESS;
        }

        $this->info("Gave {$stored} invoices one line.");

        return $skipped > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function plain(string $text): string
    {
        return OutputFormatter::escape(preg_replace('/[\x00-\x1F\x7F]/u', '', $text) ?? '');
    }
}
