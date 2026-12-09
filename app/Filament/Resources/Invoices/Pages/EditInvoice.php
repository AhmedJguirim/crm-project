<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Enums\InvoiceStatus;
use App\Exceptions\InvoiceLinesRefused;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Tables\InvoicesTable;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Invoice;
use App\Models\InvoiceLine;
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
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * @method Invoice getRecord()
 */
class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    /**
     * The status the invoice had when this page last loaded or saved it. Server-owned: a browser update is refused.
     */
    #[Locked]
    public ?string $statusWhenOpened = null;

    protected ?InvoiceStatus $statusBeforeSave = null;

    /**
     * The stored status that was kept because the form still carried an older one the user never changed.
     */
    protected ?InvoiceStatus $statusKeptAfterStaleEdit = null;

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

        $lines = $record->displayLines()->map(fn (InvoiceLine $line): array => [
            'description' => $line->description,
            'quantity' => $line->quantity,
            'unit_price' => $line->unit_price,
            'tax_rate' => $line->tax_rate,
        ])->values()->all();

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
                    app(InvoiceLines::class)->replace($record, BillingDocumentFields::linesForService($lines));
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
     * Remembers the status the form was filled with, to tell later whether the user changed the status field.
     */
    protected function afterFill(): void
    {
        $this->statusWhenOpened = $this->getRecord()->status->value;
    }

    /**
     * When the form still sends the status it was opened with but the stored status has moved since, the user did not
     * change the field: the stored status is kept (so a Sent invoice is not turned back into a Draft and a member is
     * not refused for a field they never touched). A status the user picked is left to the usual rules.
     */
    protected function beforeValidate(): void
    {
        $submitted = $this->data['status'] ?? null;
        $submitted = $submitted instanceof InvoiceStatus ? $submitted->value : $submitted;
        $stored = $this->getRecord()->status;

        if ($this->statusWhenOpened === null || $submitted !== $this->statusWhenOpened || $stored->value === $this->statusWhenOpened) {
            return;
        }

        $this->data['status'] = $stored->value;
        $this->statusKeptAfterStaleEdit = $stored;
    }

    /**
     * A save that fails validation leaves the corrected status in the form; it goes back to the status the page was
     * opened with, so the next save finds the page stale again and warns.
     */
    protected function onValidationError(ValidationException $exception): void
    {
        parent::onValidationError($exception);

        $this->restoreStatusKeptAfterStaleEdit();
    }

    private function restoreStatusKeptAfterStaleEdit(): void
    {
        if ($this->statusKeptAfterStaleEdit === null) {
            return;
        }

        $this->data['status'] = $this->statusWhenOpened;
        $this->statusKeptAfterStaleEdit = null;
    }

    /**
     * Remembers the stored status, so that afterSave() can tell a cancellation from an ordinary save.
     */
    protected function beforeSave(): void
    {
        $this->statusBeforeSave = $this->getRecord()->status;
    }

    /**
     * Writes the security log line when this save moved the invoice to Cancelled, tells the user when a stale status
     * was kept, and moves the baseline to what this save stored.
     */
    protected function afterSave(): void
    {
        $this->logCancellation();

        if ($this->statusKeptAfterStaleEdit !== null) {
            $label = $this->statusKeptAfterStaleEdit->getLabel();

            Notification::make()
                ->warning()
                ->title(NotificationText::plain('Status not changed'))
                ->body(NotificationText::plain("This invoice was marked as {$label} after you opened it, so its status stays {$label}. Your other changes were saved."))
                ->send();
        }

        $this->statusWhenOpened = $this->getRecord()->status->value;
        $this->statusKeptAfterStaleEdit = null;
    }

    private function logCancellation(): void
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
