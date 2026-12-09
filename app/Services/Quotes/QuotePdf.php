<?php

namespace App\Services\Quotes;

use App\Models\Organization;
use App\Models\Quote;
use App\Support\OrganizationLogo;
use Barryvdh\DomPDF\Facade\Pdf as PdfFactory;
use Barryvdh\DomPDF\PDF;

/**
 * The single place a quote PDF is built.
 */
final class QuotePdf
{
    /**
     * What the `pdf.quote` view needs. The caller must run inside the quote's tenant context.
     *
     * @return array{quote: Quote, organization: Organization, logoDataUri: ?string}
     */
    public static function viewData(Quote $quote): array
    {
        $quote->load(['contact', 'company.address', 'deal', 'organization', 'lines']);

        return [
            'quote' => $quote,
            'organization' => $quote->organization,
            'logoDataUri' => OrganizationLogo::dataUri($quote->organization),
        ];
    }

    /**
     * The caller must run inside the quote's tenant context (the lines, the contact and the company are tenant-scoped).
     */
    public static function make(Quote $quote): PDF
    {
        return PdfFactory::loadView('pdf.quote', self::viewData($quote))->setPaper('a4');
    }

    /**
     * A download name without path separators or non-ASCII characters.
     */
    public static function fileName(Quote $quote): string
    {
        $name = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $quote->quote_number), '-.');

        return ($name === '' ? "quote-{$quote->id}" : $name).'.pdf';
    }
}
