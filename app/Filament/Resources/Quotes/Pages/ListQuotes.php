<?php

namespace App\Filament\Resources\Quotes\Pages;

use App\Filament\Actions\ExportQuotesAction;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListQuotes extends ListRecords
{
    use ResolvesReadableTableRecordKeys;
    use SanitizesTableSearch;

    protected static string $resource = QuoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExportQuotesAction::forList(),
            CreateAction::make(),
        ];
    }
}
