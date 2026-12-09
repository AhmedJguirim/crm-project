<?php

namespace App\Filament\Resources\Quotes\Pages;

use App\Exceptions\LinesRefused;
use App\Filament\Resources\Quotes\Actions\ConvertQuoteToInvoiceAction;
use App\Filament\Resources\Quotes\Actions\QuoteStatusActions;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Services\Quotes\QuoteLines;
use App\Support\NotificationText;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * @method Quote getRecord()
 */
class EditQuote extends EditRecord
{
    protected static string $resource = QuoteResource::class;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    protected function getHeaderActions(): array
    {
        return [
            ...QuoteStatusActions::all(),
            ConvertQuoteToInvoiceAction::make(),
            ConvertQuoteToInvoiceAction::viewInvoice(),
            DeleteAction::make(),
        ];
    }

    /**
     * Fills the lines of the quote. The totals are never part of the form.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['lines'] = $this->getRecord()->lines->map(fn (QuoteLine $line): array => [
            'description' => $line->description,
            'quantity' => $line->quantity,
            'unit_price' => $line->unit_price,
            'tax_rate' => $line->tax_rate,
        ])->values()->all();

        unset($data['amount'], $data['tax_total']);

        return $data;
    }

    /**
     * Writes the lines (and with them the totals) first, then the other fields, in one transaction: a refusal writes
     * nothing, not even the notes. A typed total is dropped.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $lines = $data['lines'] ?? null;
        $data = Arr::except($data, ['amount', 'tax_total', 'lines']);

        try {
            return DB::transaction(function () use ($record, $data, $lines): Model {
                if (is_array($lines)) {
                    app(QuoteLines::class)->replace($record, BillingDocumentFields::linesForService($lines));
                }

                return parent::handleRecordUpdate($record, $data);
            });
        } catch (LinesRefused $exception) {
            Notification::make()
                ->danger()
                ->title(NotificationText::plain('Quote not saved'))
                ->body(NotificationText::plain($exception->getMessage()))
                ->send();

            throw new Halt;
        }
    }
}
