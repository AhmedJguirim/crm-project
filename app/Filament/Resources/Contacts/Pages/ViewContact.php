<?php

namespace App\Filament\Resources\Contacts\Pages;

use App\Filament\Actions\LogActivityAction;
use App\Filament\Actions\MergeContactsAction;
use App\Filament\Actions\QuickTaskAction;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Contacts\Widgets\ContactDetailsWidget;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\User;
use App\Services\Contacts\ContactEmails;
use App\Support\Mail\ContactMailLimits;
use App\Support\Mail\EmailSuppression;
use App\Support\MergedRecordText;
use App\Support\NotificationText;
use App\Support\Security\SecurityLog;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Throwable;

/**
 * @method Contact getRecord()
 */
class ViewContact extends Page
{
    use InteractsWithRecord;

    protected static string $resource = ContactResource::class;

    protected string $view = 'filament.resources.contacts.pages.view-contact';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public function getSubheading(): string|Htmlable|null
    {
        $contact = $this->getRecord();

        if (! $contact->isMerged()) {
            return parent::getSubheading();
        }

        $survivorName = MergedRecordText::finalSurvivor($contact)?->name;

        return $survivorName === null
            ? 'This record was merged and is read-only.'
            : "Merged into {$survivorName}. This record is read-only.";
    }

    public function getFooterWidgetsColumns(): int|array
    {
        return 3;
    }

    protected function getFooterWidgets(): array
    {
        return [
            ContactDetailsWidget::class,
            ContactActivityFeed::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            MergeContactsAction::mergedIntoLink()
                ->record($this->getRecord()),

            QuickTaskAction::makeForContact($this->getRecord())
                ->visible(! $this->getRecord()->isMerged()),

            Action::make('sendEmail')
                ->authorize('update')
                ->record($this->getRecord())
                ->label('Send email')
                ->icon(Heroicon::OutlinedEnvelope)
                ->color('gray')
                ->visible(fn (): bool => ! $this->getRecord()->isMerged() && ! $this->getRecord()->trashed())
                ->disabled(fn (): bool => ! ContactEmails::isSendableAddress($this->getRecord()->email))
                ->tooltip(fn (): ?string => match (true) {
                    blank($this->getRecord()->email) => 'Add an email address to this contact first.',
                    ! ContactEmails::isSendableAddress($this->getRecord()->email) => "Correct this contact's email address first.",
                    default => null,
                })
                ->modalHeading(fn (): string => 'Email '.$this->getRecord()->name)
                ->modalDescription(fn (): string => 'To '.$this->getRecord()->email.'. Replies go to your email address.')
                ->modalSubmitActionLabel('Send')
                ->schema([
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
                ])
                ->fillForm(fn (): array => $this->sendEmailDefaults())
                ->action(fn (array $data) => $this->sendEmail($data)),

            LogActivityAction::forContact(),
            Action::make('customFields')
                ->label('Custom Fields')
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->color('gray')
                ->modalHeading('Custom Fields')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->schema(function (): array {
                    $record = $this->getRecord();
                    $fields = $record->customFieldDefinitions()
                        ->filter(fn (CustomField $field): bool => $field->formatValue($record->customFieldValue($field->key)) !== null);

                    if ($fields->isEmpty()) {
                        return [
                            TextEntry::make('empty')
                                ->hiddenLabel()
                                ->state('This contact has no custom field values.'),
                        ];
                    }

                    return $fields
                        ->map(fn (CustomField $field): TextEntry => TextEntry::make("custom_field_{$field->key}")
                            ->label($field->name)
                            ->state($field->formatValue($record->customFieldValue($field->key))))
                        ->all();
                }),

            EditAction::make()
                ->record($this->getRecord()),
        ];
    }

    /**
     * The prefill of the Send email modal (a wording the user can change; nothing of it is stored).
     *
     * @return array<string, string>
     */
    private function sendEmailDefaults(): array
    {
        return [
            'subject' => '',
            'message' => "Hello {$this->getRecord()->name},\n\n\n\nKind regards,\n".auth()->user()->name,
        ];
    }

    /**
     * Queues a plain-text mail to the contact's own address (FEAT-176). The contact is read again and refused, with a
     * notification and nothing written, when it was merged or deleted, has no address, the address is marked "Do not
     * email" or a mail cap is reached. The recipient is never taken from the form data. The counters are given back if
     * queuing fails. Authorization is the action's `update` check, re-run by Filament when the action is called.
     *
     * @param  array<string, mixed>  $data
     */
    private function sendEmail(array $data): void
    {
        $contact = $this->getRecord()->refresh();
        /** @var User $user */
        $user = auth()->user();

        if ($contact->isMerged()) {
            $this->refuseEmail('Email not sent', 'This contact was merged. Email the contact it was merged into.');

            return;
        }

        if ($contact->trashed()) {
            $this->refuseEmail('Email not sent', 'This contact is deleted. Restore it before emailing them.');

            return;
        }

        if (blank($contact->email)) {
            $this->refuseEmail('Email not sent', 'This contact has no email address. Add one before emailing them.');

            return;
        }

        if (! ContactEmails::isSendableAddress($contact->email)) {
            $this->refuseEmail('Email not sent', "This contact's email address cannot receive mail from the app. Correct it on the contact first.");

            return;
        }

        $suppressing = EmailSuppression::suppressingContact($contact->organization_id, $contact->email);

        if ($suppressing !== null) {
            SecurityLog::refusal('contact_mail.refused', ['contact_id' => $contact->getKey(), 'reason' => 'suppressed']);
            $this->refuseEmail('Email not sent', EmailSuppression::refusalMessage($suppressing));

            return;
        }

        $refusal = ContactMailLimits::claim($contact->organization, $user);

        if ($refusal !== null) {
            SecurityLog::refusal('contact_mail.refused', ['contact_id' => $contact->getKey(), 'reason' => 'limit']);
            $this->refuseEmail('Too many emails', $refusal);

            return;
        }

        try {
            app(ContactEmails::class)->queue($contact, $user, (string) $data['subject'], (string) $data['message']);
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

    private function refuseEmail(string $title, string $body): void
    {
        Notification::make()->danger()->title(NotificationText::plain($title))->body(NotificationText::plain($body))->send();
    }
}
