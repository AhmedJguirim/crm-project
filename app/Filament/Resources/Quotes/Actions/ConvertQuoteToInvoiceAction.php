<?php

namespace App\Filament\Resources\Quotes\Actions;

use App\Enums\DealStatus;
use App\Enums\QuoteStatus;
use App\Exceptions\QuoteConversionRefused;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\AbilityCheck;
use App\Models\Invoice;
use App\Models\Quote;
use App\Services\Quotes\QuoteConversion;
use App\Support\NotificationText;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * The actions of an accepted quote that turn it into an invoice: "Convert to Invoice" (needs the `changeStatus`
 * ability, with a "Mark deal as won" box) and, once converted, a link to the invoice.
 */
class ConvertQuoteToInvoiceAction
{
    public static function make(): Action
    {
        return Action::make('convertToInvoice')
            ->authorize('changeStatus')
            ->label('Convert to Invoice')
            ->icon(Heroicon::OutlinedDocumentCurrencyDollar)
            ->color('primary')
            ->visible(fn (Quote $record): bool => ! $record->isConverted() && $record->status === QuoteStatus::Accepted)
            ->requiresConfirmation()
            ->modalHeading('Convert quote to invoice?')
            ->modalDescription('A Draft invoice is created with the lines, currency, VAT and bill-to of this quote. A quote can be converted only once. Changes not saved on this page are lost.')
            ->modalSubmitActionLabel('Convert to Invoice')
            ->schema(fn (Quote $record): array => self::fields($record))
            ->action(function (Quote $record, array $data, Action $action): void {
                try {
                    $result = app(QuoteConversion::class)->convert($record, (bool) ($data['mark_deal_won'] ?? false));
                } catch (QuoteConversionRefused $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Quote not converted')
                        ->body(NotificationText::plain($exception->getMessage()))
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Invoice created')
                    ->body(NotificationText::plain('Draft invoice '.$result['invoice']->invoice_number.' was created from quote '.$record->quote_number.'.'.($result['dealWon'] ? ' The deal was moved to Won.' : '')))
                    ->send();

                $action->redirect(InvoiceResource::getUrl('view', ['record' => $result['invoice']]));
            });
    }

    public static function viewInvoice(): Action
    {
        return Action::make('viewConvertedInvoice')
            ->authorize(AbilityCheck::for('viewAny', Invoice::class))
            ->label('View Invoice')
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('gray')
            ->visible(fn (Quote $record): bool => $record->converted_invoice_id !== null)
            ->url(fn (Quote $record): string => InvoiceResource::getUrl('view', ['record' => $record->converted_invoice_id]));
    }

    /**
     * The "Mark deal as won" box: only for a deal that is not Won yet, ticked for an Open deal.
     *
     * @return list<Checkbox>
     */
    private static function fields(Quote $record): array
    {
        $deal = $record->deal;

        if ($deal === null || $deal->status === DealStatus::Won) {
            return [];
        }

        return [
            Checkbox::make('mark_deal_won')
                ->label('Mark deal as won')
                ->helperText('Moves the deal "'.$deal->title.'" to Won.')
                ->default($deal->status === DealStatus::Open),
        ];
    }
}
