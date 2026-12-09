<?php

namespace App\Filament\Resources\Quotes\Tables;

use App\Enums\Currency;
use App\Enums\QuoteStatus;
use App\Filament\Actions\ExportQuotesAction;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Support\Filters\OptionSelectFilter;
use App\Filament\Support\Filters\RecordKeySelectFilter;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Quote;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class QuotesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('quote_number')
                    ->label('Quote #')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('company.name')
                    ->label('Company')
                    ->placeholder('—')
                    ->searchable()
                    ->formatStateUsing(fn (Quote $record): ?string => self::partyLabel($record->company))
                    ->url(fn (Quote $record): ?string => $record->company
                        ? CompanyResource::getUrl('edit', ['record' => $record->company])
                        : null),

                TextColumn::make('contact.name')
                    ->label('Contact')
                    ->placeholder('—')
                    ->searchable()
                    ->formatStateUsing(fn (Quote $record): ?string => self::partyLabel($record->contact))
                    ->url(fn (Quote $record): ?string => $record->contact
                        ? ContactResource::getUrl('view', ['record' => $record->contact])
                        : null)
                    ->openUrlInNewTab(),

                TextColumn::make('deal.title')
                    ->label('Deal')
                    ->placeholder('—')
                    ->url(fn (Quote $record): ?string => $record->deal
                        ? DealResource::getUrl('view', ['record' => $record->deal])
                        : null),

                TextColumn::make('amount')
                    ->label('Total')
                    ->money(fn (Quote $record): Currency => $record->currency, decimalPlaces: 2)
                    ->sortable(),

                TextColumn::make('status')
                    ->badge()
                    ->sortable(),

                TextColumn::make('issued_at')
                    ->label('Issued')
                    ->date()
                    ->sortable(),

                TextColumn::make('valid_until')
                    ->label('Valid until')
                    ->date()
                    ->sortable(),
            ])
            ->filters([
                OptionSelectFilter::make('status')
                    ->options(QuoteStatus::class)
                    ->multiple(),

                RecordKeySelectFilter::make('company_id')
                    ->label('Company')
                    ->relationship('company', 'name', fn (Builder $query): Builder => $query->whereNull('companies.deleted_at'))
                    ->searchable()
                    ->preload(),

                RecordKeySelectFilter::make('contact_id')
                    ->label('Contact')
                    ->relationship('contact', 'name', fn (Builder $query): Builder => $query->whereNull('contacts.deleted_at'))
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                Action::make('downloadPdf')
                    ->authorize('view')
                    ->label('PDF')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->url(fn (Quote $record): string => route('quotes.pdf', $record))
                    ->openUrlInNewTab(),
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    ExportQuotesAction::forSelection(),
                    DeleteBulkAction::make()->authorizeIndividualRecords(),
                ]),
            ])
            ->defaultSort('issued_at', 'desc')
            ->emptyStateHeading('No quotes yet')
            ->emptyStateDescription('Create a quote to send your prices before the work starts.');
    }

    /**
     * The name of the contact or company, with " (deleted)" when it was deleted since.
     */
    private static function partyLabel(Contact|Company|null $party): ?string
    {
        if ($party === null) {
            return null;
        }

        return $party->name.($party->trashed() ? ' (deleted)' : '');
    }
}
