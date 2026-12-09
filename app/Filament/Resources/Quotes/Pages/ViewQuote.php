<?php

namespace App\Filament\Resources\Quotes\Pages;

use App\Filament\Resources\Quotes\Actions\ConvertQuoteToInvoiceAction;
use App\Filament\Resources\Quotes\Actions\QuoteStatusActions;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Quote;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

/**
 * @method Quote getRecord()
 */
class ViewQuote extends ViewRecord
{
    protected static string $resource = QuoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...QuoteStatusActions::all(),
            ConvertQuoteToInvoiceAction::make(),
            ConvertQuoteToInvoiceAction::viewInvoice(),
            EditAction::make(),
        ];
    }
}
