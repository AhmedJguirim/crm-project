<?php

namespace App\Filament\Resources\Quotes\Actions;

use App\Enums\QuoteStatus;
use App\Exceptions\QuoteStatusRefused;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Quote;
use App\Services\Quotes\QuoteStatuses;
use App\Support\NotificationText;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * The status actions of a quote (sent, accepted, declined, expired, back to draft). Each one needs the `changeStatus`
 * ability and is shown only when the move is allowed from the current status.
 */
class QuoteStatusActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [
            self::make(
                'markAsSent',
                QuoteStatus::Sent,
                'Mark as Sent',
                Heroicon::OutlinedPaperAirplane,
                'info',
                'Mark quote as sent?',
                "The lines, currency, company and VAT exempt note can't change once the quote is sent. Changes not saved on this page are lost.",
                'Quote marked as sent',
            ),
            self::make(
                'markAsAccepted',
                QuoteStatus::Accepted,
                'Mark as Accepted',
                Heroicon::OutlinedCheckCircle,
                'success',
                'Mark quote as accepted?',
                'Use this when the client accepted the quote. Changes not saved on this page are lost.',
                'Quote marked as accepted',
            ),
            self::make(
                'markAsDeclined',
                QuoteStatus::Declined,
                'Mark as Declined',
                Heroicon::OutlinedXCircle,
                'danger',
                'Mark quote as declined?',
                'Use this when the client declined the quote. Changes not saved on this page are lost.',
                'Quote marked as declined',
            ),
            self::make(
                'markAsExpired',
                QuoteStatus::Expired,
                'Mark as Expired',
                Heroicon::OutlinedClock,
                'warning',
                'Mark quote as expired?',
                'Use this when the quote is no longer valid. Changes not saved on this page are lost.',
                'Quote marked as expired',
            ),
            self::make(
                'backToDraft',
                QuoteStatus::Draft,
                'Back to Draft',
                Heroicon::OutlinedArrowUturnLeft,
                'gray',
                'Move quote back to Draft?',
                'The quote can be edited again. Mark it as sent when it is ready. Changes not saved on this page are lost.',
                'Quote moved back to Draft',
            ),
        ];
    }

    private static function make(
        string $name,
        QuoteStatus $to,
        string $label,
        Heroicon $icon,
        string $color,
        string $heading,
        string $description,
        string $successTitle,
    ): Action {
        return Action::make($name)
            ->authorize('changeStatus')
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->visible(fn (Quote $record): bool => ! $record->isConverted() && $record->status->canMoveTo($to))
            ->requiresConfirmation()
            ->modalHeading($heading)
            ->modalDescription($description)
            ->modalSubmitActionLabel($label)
            ->action(function (Quote $record, Action $action) use ($to, $successTitle): void {
                try {
                    app(QuoteStatuses::class)->change($record, $to);
                } catch (QuoteStatusRefused $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Status not changed')
                        ->body(NotificationText::plain($exception->getMessage()))
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(NotificationText::plain($successTitle))
                    ->send();

                $action->redirect(QuoteResource::getUrl('edit', ['record' => $record]));
            });
    }
}
