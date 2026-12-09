<?php

namespace App\Http\Controllers;

use App\Models\Quote;
use App\Services\Quotes\QuotePdf;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Response;

class QuotePdfController
{
    public function __invoke(int $quote): Response
    {
        $quote = Quote::withoutGlobalScope('organization')->findOrFail($quote);

        abort_unless(
            $quote->organization?->hasMember(auth()->user()) === true,
            403,
        );

        return app(TenantContext::class)->run($quote->organization_id, function () use ($quote): Response {
            return QuotePdf::make($quote)->download(QuotePdf::fileName($quote));
        });
    }
}
