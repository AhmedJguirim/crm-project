<?php

namespace App\Filament\Actions;

use App\Filament\Support\RecordKeyField;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use App\Services\Contacts\ContactEmails;
use App\Support\Mail\ContactMailLimits;
use App\Support\Mail\EmailSuppression;
use App\Support\NotificationText;
use App\Support\Security\SecurityLog;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Throwable;

/**
 * The Send email action shared by View contact (FEAT-176) and View deal (FEAT-189): a plain-text mail queued to a
 * contact's own address. The recipient is never taken from the form data.
 */
final class SendContactEmailAction
{
    /**
     * The action of View contact: hidden for a merged or deleted contact, disabled while the address cannot be mailed.
     */
    public static function forContact(): Action
    {
        return Action::make('sendEmail')
            ->authorize('update')
            ->label('Send email')
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('gray')
            ->visible(fn (Contact $record): bool => ! $record->isMerged() && ! $record->trashed())
            ->disabled(fn (Contact $record): bool => ! ContactEmails::isSendableAddress($record->email))
            ->tooltip(fn (Contact $record): ?string => match (true) {
                blank($record->email) => 'Add an email address to this contact first.',
                ! ContactEmails::isSendableAddress($record->email) => "Correct this contact's email address first.",
                default => null,
            })
            ->modalHeading(fn (Contact $record): string => 'Email '.$record->name)
            ->modalDescription(fn (Contact $record): string => 'To '.$record->email.'. Replies go to your email address.')
            ->modalSubmitActionLabel('Send')
            ->schema(self::fields())
            ->fillForm(fn (Contact $record): array => self::defaults($record))
            ->action(fn (array $data, Contact $record) => self::send($record->refresh(), $data));
    }

    /**
     * The action of View deal: mails the deal's contact, read on the server. A hidden `contact_id` only detects a
     * contact swapped under the open modal.
     */
    public static function forDeal(): Action
    {
        return Action::make('sendEmail')
            ->authorize('update')
            ->label('Send email')
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('gray')
            ->disabled(fn (Deal $record): bool => self::dealRecipientProblem($record) !== null)
            ->tooltip(fn (Deal $record): ?string => self::dealRecipientProblem($record))
            ->modalHeading(fn (Deal $record): string => 'Email '.$record->contact?->name)
            ->modalDescription(fn (Deal $record): string => 'To '.$record->contact?->email.'. Replies go to your email address. The email is logged on the contact and on this deal.')
            ->modalSubmitActionLabel('Send')
            ->schema([
                ...self::fields(),
                RecordKeyField::hidden('contact_id'),
            ])
            ->fillForm(fn (Deal $record): array => $record->contact === null
                ? ['contact_id' => $record->contact_id]
                : self::defaults($record->contact) + ['contact_id' => $record->contact_id])
            ->action(fn (array $data, Deal $record) => self::sendForDeal($record->refresh(), $data));
    }

    /**
     * Queues a plain-text mail to the contact's own address (FEAT-176). The contact is refused, with a notification and
     * nothing written, when it was merged or deleted, has no address, the address is marked "Do not email" or a mail
     * cap is reached. The counters are given back if queuing fails. Authorization is the action's `update` check,
     * re-run by Filament when the action is called. A deal, when given, is linked to the logged Email activity.
     *
     * @param  array<string, mixed>  $data
     */
    public static function send(Contact $contact, array $data, ?Deal $deal = null): void
    {
        /** @var User $user */
        $user = auth()->user();
        $context = ['contact_id' => $contact->getKey()] + ($deal === null ? [] : ['deal_id' => $deal->getKey()]);

        if ($contact->isMerged()) {
            self::refuse('Email not sent', 'This contact was merged. Email the contact it was merged into.');

            return;
        }

        if ($contact->trashed()) {
            self::refuse('Email not sent', 'This contact is deleted. Restore it before emailing them.');

            return;
        }

        if (blank($contact->email)) {
            self::refuse('Email not sent', 'This contact has no email address. Add one before emailing them.');

            return;
        }

        if (! ContactEmails::isSendableAddress($contact->email)) {
            self::refuse('Email not sent', "This contact's email address cannot receive mail from the app. Correct it on the contact first.");

            return;
        }

        $suppressing = EmailSuppression::suppressingContact($contact->organization_id, $contact->email);

        if ($suppressing !== null) {
            SecurityLog::refusal('contact_mail.refused', $context + ['reason' => 'suppressed']);
            self::refuse('Email not sent', EmailSuppression::refusalMessage($suppressing));

            return;
        }

        $refusal = ContactMailLimits::claim($contact->organization, $user);

        if ($refusal !== null) {
            SecurityLog::refusal('contact_mail.refused', $context + ['reason' => 'limit']);
            self::refuse('Too many emails', $refusal);

            return;
        }

        try {
            app(ContactEmails::class)->queue($contact, $user, (string) $data['subject'], (string) $data['message'], $deal);
        } catch (Throwable $exception) {
            ContactMailLimits::release($contact->organization, $user);

            throw $exception;
        }

        Notification::make()
            ->success()
            ->title('Email sent')
            ->body(NotificationText::plain('It is on its way to '.mb_strtolower(trim($contact->email)).'.'))
            ->send();
    }

    /**
     * Mails the deal's current contact, read again on the server (FEAT-189). Refused with a notification, nothing
     * written or counted, when the deal has no contact, the contact is deleted, or the form's `contact_id` is not the
     * deal's contact (the contact changed while the modal was open, or the value was forged); then `send()` applies
     * the contact checks.
     *
     * @param  array<string, mixed>  $data
     */
    public static function sendForDeal(Deal $deal, array $data): void
    {
        $contact = $deal->contact()->first();

        if ($deal->contact_id === null) {
            self::refuse('Email not sent', 'This deal has no contact. Link one before emailing.');

            return;
        }

        if ($contact === null) {
            self::refuse('Email not sent', "This deal's contact is deleted. Restore it or link another contact before emailing.");

            return;
        }

        $shown = $data['contact_id'] ?? null;

        if (! is_numeric($shown) || (int) $shown !== $deal->contact_id) {
            self::refuse('Email not sent', "This deal's contact changed while you were writing. Check the recipient and send again.");

            return;
        }

        self::send($contact, $data, $deal);
    }

    /**
     * Why the deal's contact cannot be mailed now, as a tooltip with no user text, or null when it can.
     */
    private static function dealRecipientProblem(Deal $deal): ?string
    {
        if ($deal->contact_id === null) {
            return 'Link a contact to this deal first.';
        }

        $contact = $deal->contact()->first();

        return match (true) {
            $contact === null => "This deal's contact is deleted. Restore it or link another contact first.",
            $contact->isMerged() => "This deal's contact was merged. Link the contact it was merged into first.",
            blank($contact->email) => "Add an email address to this deal's contact first.",
            ! ContactEmails::isSendableAddress($contact->email) => "Correct the email address of this deal's contact first.",
            default => null,
        };
    }

    /**
     * @return list<TextInput|Textarea>
     */
    private static function fields(): array
    {
        return [
            TextInput::make('subject')
                ->label('Subject')
                ->required()
                ->maxLength(ContactEmails::MAX_SUBJECT_LENGTH)
                ->rules(['not_regex:/[\r\n]/'])
                ->validationMessages(['not_regex' => 'The subject must be one line.']),
            Textarea::make('message')
                ->label('Message')
                ->required()
                ->rows(10)
                ->maxLength(ContactEmails::MAX_MESSAGE_LENGTH),
        ];
    }

    /**
     * The prefill of the modal (a wording the user can change; nothing of it is stored).
     *
     * @return array<string, string>
     */
    private static function defaults(Contact $contact): array
    {
        return [
            'subject' => '',
            'message' => "Hello {$contact->name},\n\n\n\nKind regards,\n".auth()->user()->name,
        ];
    }

    private static function refuse(string $title, string $body): void
    {
        Notification::make()->danger()->title(NotificationText::plain($title))->body(NotificationText::plain($body))->send();
    }
}
