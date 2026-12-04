<?php

namespace App\Filament\Resources\EmailTemplates\Schemas;

use App\Filament\Support\GuardedRichEditor;
use App\Models\EmailTemplate;
use App\Services\Contacts\ContactEmails;
use App\Support\Mail\ContactMailBody;
use App\Support\Mail\ContactMailBodyRule;
use App\Support\Mail\MergeFields;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class EmailTemplateForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Name')
                    ->required()
                    ->maxLength(100)
                    ->dehydrateStateUsing(fn (?string $state): string => trim((string) $state))
                    ->rule(fn (?EmailTemplate $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if (! self::nameIsTaken(CurrentOrganization::get()->getKey(), (string) $value, $record?->getKey())) {
                            return;
                        }

                        $fail('Another email template already has this name.');
                    }),
                TextInput::make('subject')
                    ->label('Subject')
                    ->required()
                    ->maxLength(ContactEmails::MAX_SUBJECT_LENGTH)
                    ->rules(['not_regex:/[\r\n]/'])
                    ->validationMessages(['not_regex' => 'The subject must be one line.'])
                    ->helperText('Merge fields work here too.')
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $unknown = MergeFields::unknownIn((string) $value);

                        if ($unknown !== []) {
                            $fail(MergeFields::unknownMessage($unknown));
                        }
                    }),
                GuardedRichEditor::make('body')
                    ->label('Message')
                    ->markAsRequired()
                    ->toolbarButtons([['bold', 'italic', 'underline', 'link'], ['bulletList', 'orderedList', 'blockquote'], ['undo', 'redo']])
                    ->fileAttachments(false)
                    ->linkProtocols(['http', 'https', 'mailto'])
                    ->rule(fn (GuardedRichEditor $component): ContactMailBodyRule => new ContactMailBodyRule($component))
                    ->rule(fn (GuardedRichEditor $component): Closure => function (string $attribute, mixed $value, Closure $fail) use ($component): void {
                        if ($value === null) {
                            return;
                        }

                        $html = $component->getTipTapEditor()->setContent($value)->getHTML();
                        $unknown = MergeFields::unknownIn(ContactMailBody::sanitize($html));

                        if ($unknown !== []) {
                            $fail(MergeFields::unknownMessage($unknown));
                        }
                    })
                    ->helperText(MergeFields::helperText())
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Whether another template of the organization already has this name, ignoring case and surrounding spaces.
     * Compared in PHP so no raw SQL is involved.
     */
    public static function nameIsTaken(int $organizationId, string $name, ?int $exceptId = null): bool
    {
        $wanted = mb_strtolower(trim($name));

        return EmailTemplate::query()
            ->forOrganization($organizationId)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->pluck('name')
            ->contains(fn (string $existing): bool => mb_strtolower(trim($existing)) === $wanted);
    }
}
