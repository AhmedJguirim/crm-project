<?php

namespace App\Services\Invoices;

use App\Models\Invoice;
use App\Support\OrganizationLogo;
use Barryvdh\DomPDF\Facade\Pdf as PdfFactory;
use Barryvdh\DomPDF\PDF;

/**
 * The single place an invoice PDF is built: the download and the invoice mail attachment both go through it.
 */
final class InvoicePdf
{
    /**
     * The caller must run inside the invoice's tenant context (the lines, the contact and the company are tenant-scoped).
     */
    public static function make(Invoice $invoice): PDF
    {
        $invoice->load(['contact', 'company.address', 'deal.pipelineStage', 'organization', 'lines']);

        return PdfFactory::loadView('pdf.invoice', [
            'invoice' => $invoice,
            'organization' => $invoice->organization,
            'logoDataUri' => OrganizationLogo::dataUri($invoice->organization),
        ])->setPaper('a4');
    }

    /**
     * A download name without path separators or non-ASCII characters (SB-09).
     */
    public static function fileName(Invoice $invoice): string
    {
        $name = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $invoice->invoice_number), '-.');

        return ($name === '' ? "invoice-{$invoice->id}" : $name).'.pdf';
    }
}
