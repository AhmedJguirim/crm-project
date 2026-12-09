<?php

namespace App\Filament\Actions;

use App\Filament\Actions\Concerns\QueuesExports;
use App\Jobs\ExportQuotesJob;
use App\Models\Quote;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The two ways to export quotes from the quotes list: everything the table shows (tab, search, filters and sort
 * applied, across all pages), or the selected rows. Both queue an `ExportQuotesJob`.
 */
class ExportQuotesAction
{
    use QueuesExports;

    public static function forList(): Action
    {
        return Action::make('exportQuotes')
            ->authorize('export')
            ->label('Export')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->modalHeading('Export quotes')
            ->modalDescription('Exports the quotes the list shows now, across all pages.')
            ->schema([self::exportFormatField()])
            ->action(function (array $data, HasTable $livewire): void {
                $ids = $livewire->getFilteredSortedTableQuery()
                    ->pluck('quotes.id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

                self::queueExport($ids, self::exportFormatOf($data), 'quotes', ExportQuotesJob::class);
            });
    }

    public static function forSelection(): BulkAction
    {
        return BulkAction::make('exportSelected')
            ->authorize('export')
            ->authorizeIndividualRecords('export')
            ->label('Export selected')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->modalHeading('Export selected quotes')
            ->schema([self::exportFormatField()])
            ->action(function (Collection $records, array $data): void {
                /** @var EloquentCollection<int, Quote> $records */
                self::queueExport($records->modelKeys(), self::exportFormatOf($data), 'quotes', ExportQuotesJob::class);
            })
            ->deselectRecordsAfterCompletion();
    }
}
