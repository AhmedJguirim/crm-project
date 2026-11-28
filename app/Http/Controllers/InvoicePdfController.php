<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Support\OrganizationLogo;
use App\Support\Tenancy\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

class InvoicePdfController
{
    public function __invoke(int $invoice): Response
    {
        $invoice = Invoice::withoutGlobalScope('organization')->findOrFail($invoice);

        abort_unless(
            $invoice->organization?->hasMember(auth()->user()) === true,
            403,
        );

        return app(TenantContext::class)->run($invoice->organization_id, function () use ($invoice): Response {
            $invoice->load(['contact', 'deal.pipelineStage', 'organization', 'lines']);

            $pdf = Pdf::loadView('pdf.invoice', [
                'invoice' => $invoice,
                'organization' => $invoice->organization,
                'logoDataUri' => OrganizationLogo::dataUri($invoice->organization),
            ])->setPaper('a4');

            return $pdf->download($this->downloadName($invoice));
        });
    }

    /**
     * A download name without path separators or non-ASCII characters (SB-09).
     */
    private function downloadName(Invoice $invoice): string
    {
        $name = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $invoice->invoice_number), '-.');

        return ($name === '' ? "invoice-{$invoice->id}" : $name).'.pdf';
    }
}
