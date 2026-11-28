<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Enums\InvoiceStatus;
use App\Exceptions\InvoiceLinesRefused;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Filament\Resources\Invoices\Tables\InvoicesTable;
use App\Models\Invoice;
use App\Services\Invoices\InvoiceLines;
use App\Support\NotificationText;
use App\Support\Security\SecurityLog;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * @method Invoice getRecord()
 */
class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    protected ?InvoiceStatus $statusBeforeSave = null;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()->using(fn (Invoice $record): bool => InvoicesTable::deleteInvoice($record)),
        ];
    }

    /**
     * Fills the lines of the invoice; an invoice made before lines existed gets one line built from its amount (the
     * same rule as the backfill), so the total is unchanged. The amount is never part of the form.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        $lines = $record->lines()->get()->map(fn ($line): array => [
            'description' => $line->description,
            'quantity' => $line->quantity,
            'unit_price' => $line->unit_price,
        ])->all();

        if ($lines === []) {
            $lines = [[
                'description' => $record->deal?->title ?? "Invoice {$record->invoice_number}",
                'quantity' => '1.00',
                'unit_price' => $record->amount,
            ]];
        }

        $data['lines'] = $lines;
        unset($data['amount']);

        return $data;
    }

    /**
     * Writes the lines (and with them the amount) first, then the other fields, in one transaction: a refusal writes
     * nothing, not even the status. A typed amount is dropped.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $lines = $data['lines'] ?? null;
        $data = Arr::except($data, ['amount', 'lines']);

        try {
            return DB::transaction(function () use ($record, $data, $lines): Model {
                if (is_array($lines)) {
                    app(InvoiceLines::class)->replace($record, InvoiceForm::linesForService($lines));
                }

                return parent::handleRecordUpdate($record, $data);
            });
        } catch (InvoiceLinesRefused $exception) {
            Notification::make()
                ->danger()
                ->title(NotificationText::plain('Invoice not saved'))
                ->body(NotificationText::plain($exception->getMessage()))
                ->send();

            throw new Halt;
        }
    }

    /**
     * Remembers the stored status, so that afterSave() can tell a cancellation from an ordinary save.
     */
    protected function beforeSave(): void
    {
        $this->statusBeforeSave = $this->getRecord()->status;
    }

    /**
     * Writes the security log line when this save moved the invoice to Cancelled.
     */
    protected function afterSave(): void
    {
        if ($this->statusBeforeSave === null || $this->statusBeforeSave === InvoiceStatus::Cancelled) {
            return;
        }

        if ($this->getRecord()->status !== InvoiceStatus::Cancelled) {
            return;
        }

        SecurityLog::warning('invoice.cancelled', auth()->user(), [
            'invoice_id' => $this->getRecord()->getKey(),
            'from_status' => $this->statusBeforeSave->value,
            'source' => 'edit_form',
        ]);
    }
}
