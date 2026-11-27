<?php

namespace App\Filament\Actions;

use App\Enums\MergeSide;
use App\Exceptions\ContactMergeRefused;
use App\Exceptions\DuplicateCustomFieldValueException;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Models\Contact;
use App\Models\CustomField;
use App\Services\Contacts\ContactMerger;
use App\Services\Contacts\PossibleDuplicateContacts;
use App\Support\MergedRecordText;
use App\Support\NotificationText;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * The bulk "Merge" of the contacts list: the admin or owner selects exactly two contacts, picks the one to keep and, for
 * every field where the two differ, the value to keep; `ContactMerger` does the merge. The selection is checked before
 * any record is fetched ("select all" across pages would otherwise load every contact), and every refusal is a plain
 * notification. The form offers only the two contact ids, so the browser never sends a side: it is computed on the server.
 *
 * `forDuplicates()` is the same merge from the edit page of a contact: the "Merge" link next to the duplicate warning of the
 * phone and name fields. The other contact is picked in the modal among the contacts the warning lists, and every id
 * the browser sends is checked again on the server against that same query.
 *
 * `mergedIntoLink()` is the header button of a merged contact's pages that opens the contact at the end of its merge chain.
 */
class MergeContactsAction
{
    private const FIELD_LABELS = [
        'name' => 'Name',
        'email' => 'Email',
        'phone' => 'Phone',
        'status' => 'Status',
        'lead_source' => 'Lead source',
        'owner_id' => 'Contact owner',
    ];

    private const PAIR_RELATIONS = ['owner.organizations'];

    private const NOT_EXACTLY_TWO = 'Select exactly two contacts to merge.';

    private const STALE = 'One of these contacts was deleted or merged in the meantime. Refresh the page and try again.';

    public static function forSelection(): BulkAction
    {
        return BulkAction::make('merge')
            ->authorize('mergeAny')
            ->authorizeIndividualRecords('merge')
            ->label('Merge')
            ->icon(Heroicon::OutlinedArrowsPointingIn)
            ->color('danger')
            ->modalHeading('Merge 2 contacts')
            ->modalDescription('Pick the contact to keep. The other one is deleted and can never be restored: its activities, deals, tasks, invoices, tags and companies move to the contact you keep. This can\'t be undone.')
            ->modalSubmitActionLabel('Merge')
            ->mountUsing(function (BulkAction $action, ?Schema $schema, ListContacts $livewire): void {
                $pair = self::selectedPair($action, $livewire);

                if ($pair === null) {
                    self::refuse(self::NOT_EXACTLY_TWO, $action);

                    return;
                }

                if ($pair->contains(fn (Contact $contact): bool => $contact->trashed())) {
                    self::refuse('Deleted contacts can\'t be merged. Pick two contacts that aren\'t deleted.', $action);

                    return;
                }

                $form = self::form($pair);

                $defaults = $form['defaults'][$form['firstId']];

                $schema?->fill([...$defaults, 'values' => Arr::undot($defaults['values'])]);
            })
            ->schema(function (BulkAction $action, ListContacts $livewire): array {
                $pair = self::selectedPair($action, $livewire);

                if ($pair === null || $pair->contains(fn (Contact $contact): bool => $contact->trashed())) {
                    return [];
                }

                return self::fields($pair);
            })
            ->action(function (BulkAction $action, ListContacts $livewire, array $data): void {
                $pair = self::selectedPair($action, $livewire);

                if ($pair === null || $pair->contains(fn (Contact $contact): bool => $contact->trashed())) {
                    self::refuse(self::STALE, $action);

                    return;
                }

                self::runMerge($pair, $data, $action);
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * The "Merge" link next to the duplicate warning of the `phone` or `name` field of the contact edit form.
     *
     * @param  'phone'|'name'  $field
     */
    public static function forDuplicates(string $field): Action
    {
        return Action::make('mergeDuplicate')
            ->authorize('merge')
            ->label('Merge')
            ->link()
            ->icon(Heroicon::OutlinedArrowsPointingIn)
            ->color('danger')
            ->modalHeading('Merge 2 contacts')
            ->modalDescription('Pick the contact to keep. The other one is deleted and can never be restored: its activities, deals, tasks, invoices, tags and companies move to the contact you keep. Unsaved changes on this form are lost: the merge uses the saved values of both contacts. This can\'t be undone.')
            ->modalSubmitActionLabel('Merge')
            ->visible(function (?Contact $record, Get $schemaGet, mixed $livewire) use ($field): bool {
                if (! $livewire instanceof EditContact || $record === null || ! $record->exists || $record->isMerged() || $record->trashed()) {
                    return false;
                }

                return self::duplicateCandidates($field, $schemaGet, $record)?->exists() === true;
            })
            ->mountUsing(function (Action $action, ?Schema $schema, ?Contact $record, Get $schemaGet) use ($field): void {
                $other = $record === null ? null : self::candidateOptions(self::duplicateCandidates($field, $schemaGet, $record))->first();

                if ($record === null || $other === null) {
                    self::refuse(self::STALE, $action);

                    return;
                }

                $pair = self::pairOf($record, $other);
                $defaults = self::form($pair)['defaults'][$pair[0]->id];

                $schema?->fill([...$defaults, 'with' => $other->id, 'values' => Arr::undot($defaults['values'])]);
            })
            ->schema(function (?Contact $record, Get $schemaGet) use ($field): array {
                if ($record === null) {
                    return [];
                }

                $query = self::duplicateCandidates($field, $schemaGet, $record);

                return [
                    Select::make('with')
                        ->label('Merge with')
                        ->options(fn (): array => self::candidateOptions($query)->mapWithKeys(fn (Contact $contact): array => [$contact->id => self::candidateLabel($contact)])->all())
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (Set $set, mixed $state) use ($query, $record): void {
                            $other = self::candidateById($query, $state);

                            if ($other === null) {
                                return;
                            }

                            $pair = self::pairOf($record, $other);
                            $defaults = self::form($pair)['defaults'][$pair[0]->id];

                            $set('survivor', $defaults['survivor']);
                            $set('values', Arr::undot($defaults['values']));
                        }),
                    Group::make()->schema(function (Get $get) use ($query, $record): array {
                        $other = self::candidateById($query, $get('with'));

                        return $other === null ? [] : self::fields(self::pairOf($record, $other));
                    }),
                ];
            })
            ->action(function (Action $action, ?Contact $record, Get $schemaGet, mixed $livewire, array $data) use ($field): void {
                $live = $record === null ? null : Contact::query()->with(self::PAIR_RELATIONS)->whereKey($record->id)->first();

                if ($live === null || $live->isMerged()) {
                    self::refuse(self::STALE, $action);

                    return;
                }

                $other = self::candidateById(self::duplicateCandidates($field, $schemaGet, $live), $data['with'] ?? null);

                if ($other === null || ! Gate::allows('merge', $other)) {
                    self::refuse(self::STALE, $action);

                    return;
                }

                $merged = self::runMerge(self::pairOf($live, $other), $data, $action);

                if ($merged === null) {
                    return;
                }

                $livewire->redirect(ContactResource::getUrl('edit', ['record' => $merged]));
            });
    }

    public static function mergedIntoLink(): Action
    {
        return Action::make('mergedInto')
            ->label(fn (Contact $record): string => 'Merged into '.MergedRecordText::finalSurvivor($record)?->name)
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->color('gray')
            ->url(fn (Contact $record): string => ContactResource::getUrl('view', ['record' => MergedRecordText::finalSurvivor($record)]))
            ->visible(fn (Contact $record): bool => $record->isMerged() && MergedRecordText::finalSurvivor($record) !== null);
    }

    /**
     * Sends a "Not merged" notification and closes the modal.
     */
    private static function refuse(string $message, Action $action): void
    {
        Notification::make()
            ->title('Not merged')
            ->body(NotificationText::plain($message))
            ->danger()
            ->send();

        $action->cancel();
    }

    /**
     * Merges the pair as the form says: the survivor is the contact picked in `survivor`, every other field takes the
     * side picked in `values`. A refusal is a plain notification and the result is null; a custom-field clash keeps the modal open.
     *
     * @param  Collection<int, Contact>  $pair
     * @param  array<string, mixed>  $data
     */
    private static function runMerge(Collection $pair, array $data, Action $action): ?Contact
    {
        $survivor = $pair->firstWhere('id', (int) ($data['survivor'] ?? 0));
        $loser = $pair->firstWhere('id', '!=', $survivor?->id);

        if ($survivor === null || $loser === null) {
            self::refuse(self::STALE, $action);

            return null;
        }

        $choices = collect(Arr::dot($data['values'] ?? []))
            ->map(fn (mixed $id): MergeSide => (int) $id === $survivor->id ? MergeSide::Survivor : MergeSide::Loser)
            ->all();

        $loserName = $loser->name;

        try {
            $merged = app(ContactMerger::class)->merge($survivor, $loser, $choices, Auth::user());
        } catch (ContactMergeRefused $e) {
            self::refuse($e->getMessage(), $action);

            return null;
        } catch (DuplicateCustomFieldValueException $e) {
            Notification::make()
                ->title('Not merged')
                ->body(NotificationText::plain("Another contact already has this {$e->fieldName}. Keep the other value for {$e->fieldName}, or change that contact first."))
                ->danger()
                ->send();

            if ($action instanceof BulkAction) {
                $action->deselectRecordsAfterCompletion(false);
            }

            $action->halt();

            return null;
        }

        Notification::make()
            ->title('Contacts merged')
            ->body(NotificationText::plain("{$loserName} was merged into {$merged->name}."))
            ->success()
            ->send();

        return $merged;
    }

    /**
     * The contacts the duplicate warning of the field lists, or null when it shows nothing: the same builders as the warning.
     *
     * @param  'phone'|'name'  $field
     * @return Builder<Contact>|null
     */
    private static function duplicateCandidates(string $field, Get $schemaGet, Contact $record): ?Builder
    {
        return match ($field) {
            'phone' => PossibleDuplicateContacts::withSamePhone($schemaGet('phone'), $record),
            'name' => PossibleDuplicateContacts::withSameNameAndCompany($schemaGet('name'), $schemaGet('companies'), $record),
            default => null,
        };
    }

    /**
     * The first ten candidates, by name then id.
     *
     * @param  Builder<Contact>|null  $query
     * @return Collection<int, Contact>
     */
    private static function candidateOptions(?Builder $query): Collection
    {
        if ($query === null) {
            return new Collection;
        }

        return (clone $query)->with(self::PAIR_RELATIONS)->orderBy('name')->orderBy('id')->limit(10)->get();
    }

    /**
     * The candidate with this id, or null when the id is not text or a number or is not a candidate.
     *
     * @param  Builder<Contact>|null  $query
     */
    private static function candidateById(?Builder $query, mixed $id): ?Contact
    {
        if ($query === null || (! is_int($id) && ! (is_string($id) && ctype_digit($id) && strlen($id) <= 18))) {
            return null;
        }

        return (clone $query)->with(self::PAIR_RELATIONS)->whereKey((int) $id)->first();
    }

    /**
     * @return Collection<int, Contact> Oldest first.
     */
    private static function pairOf(Contact $record, Contact $other): Collection
    {
        return (new Collection([$record, $other]))
            ->sortBy(fn (Contact $contact): array => [$contact->created_at?->getTimestamp(), $contact->id])
            ->values();
    }

    private static function candidateLabel(Contact $contact): string
    {
        return $contact->name.(filled($contact->email) ? ' ('.$contact->email.')' : '');
    }

    /**
     * The two selected contacts, or null when the selection is not exactly two readable contacts. "Select all" across
     * pages and a wrong count are refused before any record is fetched.
     *
     * @return Collection<int, Contact>|null
     */
    private static function selectedPair(BulkAction $action, ListContacts $livewire): ?Collection
    {
        if ($livewire->isTrackingDeselectedTableRecords || count($livewire->selectedTableRecords) !== 2) {
            return null;
        }

        $records = $action->getIndividuallyAuthorizedSelectedRecords();

        if ($records->count() !== 2 || $records->contains(fn (mixed $record): bool => ! $record instanceof Contact)) {
            return null;
        }

        /** @var Collection<int, Contact> $records */
        return $records->sortBy(fn (Contact $contact): array => [$contact->created_at?->getTimestamp(), $contact->id])->values();
    }

    /**
     * @param  Collection<int, Contact>  $pair  Oldest first.
     * @return array<int, Radio|Section|TextEntry>
     */
    private static function fields(Collection $pair): array
    {
        $form = self::form($pair);
        [$first, $second] = [$pair[0], $pair[1]];

        $survivorRadio = Radio::make('survivor')
            ->label('Contact to keep')
            ->options([$first->id => $first->name, $second->id => $second->name])
            ->descriptions([$first->id => $first->email ?? 'No email', $second->id => $second->email ?? 'No email'])
            ->required()
            ->live()
            ->afterStateUpdated(function (Set $set, mixed $state) use ($form): void {
                if (! is_string($state) && ! is_int($state)) {
                    return;
                }

                $defaults = $form['defaults'][(int) $state]['values'] ?? null;

                if ($defaults === null) {
                    return;
                }

                foreach ($defaults as $key => $value) {
                    $set("values.{$key}", $value);
                }
            });

        if ($form['differing'] === []) {
            return [
                $survivorRadio,
                TextEntry::make('noDifferences')
                    ->hiddenLabel()
                    ->state('The two contacts have the same values in every field.'),
            ];
        }

        $radios = [];

        foreach ($form['differing'] as $key => $field) {
            $radios[] = Radio::make("values.{$key}")
                ->label($field['label'])
                ->options([$first->id => $field['display'][$first->id], $second->id => $field['display'][$second->id]])
                ->required();
        }

        return [
            $survivorRadio,
            Section::make('Values to keep')
                ->description('Only the fields where the two contacts differ are listed.')
                ->schema($radios),
        ];
    }

    /**
     * The fields where the two contacts differ with the text shown for each side, and the form state for each possible
     * survivor: the survivor's value, or the other contact's when the survivor's is blank (the rule of the service).
     *
     * @param  Collection<int, Contact>  $pair  Oldest first.
     * @return array{firstId: int, differing: array<string, array{label: string, display: array<int, string>}>, defaults: array<int, array{survivor: string, values: array<string, string>}>}
     */
    private static function form(Collection $pair): array
    {
        [$first, $second] = [$pair[0], $pair[1]];

        $fields = collect(self::FIELD_LABELS)
            ->map(fn (string $label, string $key): array => ['label' => $label, 'value' => fn (Contact $contact): mixed => $contact->getAttribute($key), 'display' => fn (Contact $contact): ?string => self::displayAttribute($contact, $key)]);

        $first->customFieldDefinitions()->each(function (CustomField $field) use ($fields): void {
            $fields->put("custom.{$field->key}", [
                'label' => $field->name,
                'value' => fn (Contact $contact): mixed => $contact->customFieldValue($field->key),
                'display' => fn (Contact $contact): ?string => $field->formatValue($contact->customFieldValue($field->key)),
            ]);
        });

        $differing = [];
        $defaults = [
            $first->id => ['survivor' => (string) $first->id, 'values' => []],
            $second->id => ['survivor' => (string) $second->id, 'values' => []],
        ];

        foreach ($fields as $key => $field) {
            $firstValue = self::normalized($field['value']($first));
            $secondValue = self::normalized($field['value']($second));

            if ($firstValue === $secondValue) {
                continue;
            }

            $differing[$key] = [
                'label' => $field['label'],
                'display' => [
                    $first->id => self::shown($field['display']($first)),
                    $second->id => self::shown($field['display']($second)),
                ],
            ];

            $defaults[$first->id]['values'][$key] = (string) ($firstValue === null ? $second->id : $first->id);
            $defaults[$second->id]['values'][$key] = (string) ($secondValue === null ? $first->id : $second->id);
        }

        return ['firstId' => $first->id, 'differing' => $differing, 'defaults' => $defaults];
    }

    private static function normalized(mixed $value): mixed
    {
        return blank($value) ? null : $value;
    }

    private static function shown(?string $text): string
    {
        return blank($text) ? '(empty)' : $text;
    }

    private static function displayAttribute(Contact $contact, string $key): ?string
    {
        $value = $contact->getAttribute($key);

        return match (true) {
            $key === 'owner_id' => $contact->ownerLabel(),
            $value instanceof BackedEnum && method_exists($value, 'getLabel') => $value->getLabel(),
            default => is_scalar($value) ? (string) $value : null,
        };
    }
}
