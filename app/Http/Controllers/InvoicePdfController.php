<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\Invoices\InvoicePdf;
use App\Support\Tenancy\TenantContext;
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
            return InvoicePdf::make($invoice)->download(InvoicePdf::fileName($invoice));
        });
    }
}
