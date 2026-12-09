<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Enums\InvoiceStatus;
use App\Exceptions\InvoiceLinesRefused;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Services\Invoices\InvoiceLines;
use App\Services\Invoices\InvoiceNumbers;
use App\Support\NotificationText;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

class CreateInvoice extends CreateRecord
{
    protected static string $resource = InvoiceResource::class;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    #[Url(as: 'contact')]
    public ?string $prefillContactId = null;

    #[Url(as: 'deal')]
    public ?string $prefillDealId = null;

    /**
     * Forces Draft status, no paid date, and the authenticated user as creator (overriding anything forged into the form data).
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = Auth::id();
        $data['status'] = InvoiceStatus::Draft;
        $data['paid_at'] = null;

        return $data;
    }

    /**
     * Saves the invoice with the number assigned by the server under a per-organization lock; the form never sends
     * one. The amount is never taken from the form: the lines are written through `InvoiceLines::replace()`, which
     * stores their sum, inside the same transaction as the number, so a refusal leaves no invoice and no gap.
     */
    protected function handleRecordCreation(array $data): Model
    {
        $organization = CurrentOrganization::find();

        abort_if($organization === null, 404);

        $lines = $data['lines'] ?? [];
        $data = Arr::except($data, ['amount', 'lines']);

        try {
            return InvoiceNumbers::withNextNumber(
                $organization,
                function (string $number) use ($data, $lines): Invoice {
                    $invoice = parent::handleRecordCreation([...$data, 'invoice_number' => $number, 'amount' => '0.00']);

                    app(InvoiceLines::class)->replace($invoice, BillingDocumentFields::linesForService($lines));

                    return $invoice;
                },
            );
        } catch (InvoiceLinesRefused $exception) {
            Notification::make()
                ->danger()
                ->title(NotificationText::plain('Invoice not created'))
                ->body(NotificationText::plain($exception->getMessage()))
                ->send();

            throw new Halt;
        }
    }

    /**
     * The create page never calls mutateFormDataBeforeFill(), so the ?deal= / ?contact= prefill is applied here.
     */
    protected function fillForm(): void
    {
        parent::fillForm();

        $prefill = $this->prefillData();

        if ($prefill === []) {
            return;
        }

        $this->form->fillPartially($prefill, array_keys($prefill));
    }

    /**
     * @return array<string, mixed>
     */
    private function prefillData(): array
    {
        $dealId = $this->positiveIntOrNull($this->prefillDealId);

        if ($dealId !== null) {
            $deal = Deal::query()->with(['contact', 'company'])->find($dealId);

            if ($deal?->contact !== null) {
                return [
                    'company_id' => BillingDocumentFields::defaultCompanyId($deal->contact_id, $deal),
                    'contact_id' => $deal->contact_id,
                    'deal_id' => $deal->id,
                    'lines' => [['description' => $deal->title, 'quantity' => '1', 'unit_price' => $deal->value, 'tax_rate' => (string) (CurrentOrganization::find()?->default_tax_rate ?? '0')]],
                ];
            }
        }

        $contactId = $this->positiveIntOrNull($this->prefillContactId);

        if ($contactId === null) {
            return [];
        }

        $contact = Contact::query()->find($contactId);

        if ($contact === null) {
            return [];
        }

        return ['company_id' => BillingDocumentFields::defaultCompanyId($contact->id), 'contact_id' => $contact->id];
    }

    private function positiveIntOrNull(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($id) ? $id : null;
    }

    protected function getRedirectUrl(): string
    {
        return InvoiceResource::getUrl('view', ['record' => $this->record]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Invoice created';
    }
}
