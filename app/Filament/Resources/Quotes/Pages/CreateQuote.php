<?php

namespace App\Filament\Resources\Quotes\Pages;

use App\Enums\QuoteStatus;
use App\Exceptions\LinesRefused;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Quote;
use App\Services\Quotes\QuoteLines;
use App\Services\Quotes\QuoteNumbers;
use App\Support\NotificationText;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

class CreateQuote extends CreateRecord
{
    protected static string $resource = QuoteResource::class;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    /**
     * Forces Draft status and the authenticated user as creator (overriding anything forged into the form data).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = Auth::id();
        $data['status'] = QuoteStatus::Draft;

        return $data;
    }

    /**
     * Saves the quote with the number assigned by the server under a per-organization lock; the form never sends one.
     * The totals are never taken from the form: the lines are written through `QuoteLines::replace()` inside the same
     * transaction as the number, so a refusal leaves no quote and no gap.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $organization = CurrentOrganization::find();

        abort_if($organization === null, 404);

        $lines = $data['lines'] ?? [];
        $data = Arr::except($data, ['amount', 'tax_total', 'lines']);

        try {
            return QuoteNumbers::withNextNumber(
                $organization,
                function (string $number) use ($data, $lines): Quote {
                    $quote = parent::handleRecordCreation([...$data, 'quote_number' => $number]);

                    app(QuoteLines::class)->replace($quote, BillingDocumentFields::linesForService($lines));

                    return $quote;
                },
            );
        } catch (LinesRefused $exception) {
            Notification::make()
                ->danger()
                ->title(NotificationText::plain('Quote not created'))
                ->body(NotificationText::plain($exception->getMessage()))
                ->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return QuoteResource::getUrl('edit', ['record' => $this->record]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Quote created';
    }
}
