<?php

namespace App\Filament\Actions;

use App\Enums\MergeSide;
use App\Exceptions\CompanyMergeRefused;
use App\Exceptions\DuplicateCustomFieldValueException;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Segments\SegmentResource;
use App\Models\Activity;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Deal;
use App\Models\Segment;
use App\Services\Companies\CompanyMerger;
use App\Support\NotificationText;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Radio;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * The bulk "Merge" of the companies list: the admin or owner selects exactly two companies, picks the one to keep and,
 * for every field where the two differ, the value to keep; `CompanyMerger` does the merge. The selection is checked
 * before any record is fetched ("select all" across pages would otherwise load every company), and every refusal is a
 * plain notification. The form offers only the two company ids, so the browser never sends a side: it is computed on
 * the server.
 *
 * The merge runs inside the request, and its cost grows with the activities and deals it moves, so a loser with more
 * than `config('companies.merge_max_moved_rows')` of them (measured with `bench:company-merge`) is refused with a
 * message that suggests keeping that company instead. The service itself is not bounded.
 *
 * `mergedIntoLink()` is the header button of a merged company's edit page that opens the company it was merged into.
 */
class MergeCompaniesAction
{
    private const FIELD_LABELS = [
        'name' => 'Name',
        'website' => 'Website',
        'phone' => 'Phone',
        'industry' => 'Industry',
        'employees' => 'Employees',
        'annual_revenue' => 'Annual revenue',
        'notes' => 'Notes',
        'owner_id' => 'Company owner',
        'company_type_id' => 'Type',
        'address_id' => 'Address',
    ];

    private const NOT_EXACTLY_TWO = 'Select exactly two companies to merge.';

    private const STALE = 'One of these companies was deleted or merged in the meantime. Refresh the page and try again.';

    public static function forSelection(): BulkAction
    {
        return BulkAction::make('merge')
            ->authorize('mergeAny')
            ->authorizeIndividualRecords('merge')
            ->label('Merge')
            ->icon(Heroicon::OutlinedArrowsPointingIn)
            ->color('danger')
            ->modalHeading('Merge 2 companies')
            ->modalDescription('Pick the company to keep. The other one is deleted and can never be restored: its activities and deals move to the company you keep, and its contacts are added to it. This can\'t be undone.')
            ->modalSubmitActionLabel('Merge')
            ->mountUsing(function (BulkAction $action, ?Schema $schema, ListCompanies $livewire): void {
                $pair = self::selectedPair($action, $livewire);

                if ($pair === null) {
                    self::refuse(self::NOT_EXACTLY_TWO, $action);

                    return;
                }

                if ($pair->contains(fn (Company $company): bool => $company->trashed())) {
                    self::refuse('Deleted companies can\'t be merged. Pick two companies that aren\'t deleted.', $action);

                    return;
                }

                $form = self::form($pair);

                $defaults = $form['defaults'][$form['firstId']];

                $schema?->fill([...$defaults, 'values' => Arr::undot($defaults['values'])]);
            })
            ->schema(function (BulkAction $action, ListCompanies $livewire): array {
                $pair = self::selectedPair($action, $livewire);

                if ($pair === null || $pair->contains(fn (Company $company): bool => $company->trashed())) {
                    return [];
                }

                return self::fields($pair);
            })
            ->action(function (BulkAction $action, ListCompanies $livewire, array $data): void {
                $pair = self::selectedPair($action, $livewire);

                if ($pair === null || $pair->contains(fn (Company $company): bool => $company->trashed())) {
                    self::refuse(self::STALE, $action);

                    return;
                }

                $survivor = $pair->firstWhere('id', (int) ($data['survivor'] ?? 0));
                $loser = $pair->firstWhere('id', '!=', $survivor?->id);

                if ($survivor === null || $loser === null) {
                    self::refuse(self::STALE, $action);

                    return;
                }

                if (self::refuseWhenTooLarge($survivor, $loser, $action)) {
                    return;
                }

                $choices = collect(Arr::dot($data['values'] ?? []))
                    ->map(fn (mixed $id): MergeSide => (int) $id === $survivor->id ? MergeSide::Survivor : MergeSide::Loser)
                    ->all();

                $loserName = $loser->name;

                try {
                    $merged = app(CompanyMerger::class)->merge($survivor, $loser, $choices, Auth::user());
                } catch (CompanyMergeRefused $e) {
                    if ($e->segmentIds === []) {
                        self::refuse($e->getMessage(), $action);

                        return;
                    }

                    self::refuseUsedInSegments($e, $action);

                    return;
                } catch (DuplicateCustomFieldValueException $e) {
                    Notification::make()
                        ->title('Not merged')
                        ->body(NotificationText::plain("Another company already has this {$e->fieldName}. Keep the other value for {$e->fieldName}, or change that company first."))
                        ->danger()
                        ->send();

                    $action->deselectRecordsAfterCompletion(false);
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Companies merged')
                    ->body(NotificationText::plain("{$loserName} was merged into {$merged->name}."))
                    ->success()
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function mergedIntoLink(): Action
    {
        return Action::make('mergedInto')
            ->label(fn (Company $record): string => 'Merged into '.$record->mergedInto?->name)
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->color('gray')
            ->url(fn (Company $record): string => CompanyResource::getUrl('edit', ['record' => $record->merged_into_id]))
            ->visible(fn (Company $record): bool => $record->isMerged() && $record->mergedInto !== null);
    }

    /**
     * Sends a "Not merged" notification and closes the modal.
     */
    private static function refuse(string $message, BulkAction $action): void
    {
        Notification::make()
            ->title('Not merged')
            ->body(NotificationText::plain($message))
            ->danger()
            ->send();

        $action->cancel();
    }

    /**
     * Refuses a loser used in segment conditions: the message names every segment and the notification links to the
     * first three, and the modal stays open so the other company can be kept instead.
     */
    private static function refuseUsedInSegments(CompanyMergeRefused $e, BulkAction $action): void
    {
        $actions = Segment::query()->whereKey($e->segmentIds)->orderBy('name')->limit(3)->get(['id', 'name'])
            ->map(fn (Segment $segment): Action => Action::make('editSegment'.$segment->id)
                ->label('Edit "'.$segment->name.'"')
                ->url(SegmentResource::getUrl('rules', ['record' => $segment])))
            ->all();

        Notification::make()
            ->title('Not merged')
            ->body(NotificationText::plain($e->getMessage()))
            ->danger()
            ->persistent()
            ->actions($actions)
            ->send();

        $action->deselectRecordsAfterCompletion(false);
        $action->halt();
    }

    /**
     * Whether the loser has more activities and deals than a merge may move at once, after sending the notification:
     * the modal stays open when the other company can be kept instead, and closes when both are too large.
     */
    private static function refuseWhenTooLarge(Company $survivor, Company $loser, BulkAction $action): bool
    {
        $max = (int) config('companies.merge_max_moved_rows');
        $moved = self::movedRows($loser);

        if ($moved <= $max) {
            return false;
        }

        if (self::movedRows($survivor) > $max) {
            self::refuse('"'.$survivor->name.'" and "'.$loser->name.'" each have more than '.Number::format($max, precision: 0).' activities and deals. Companies this large can\'t be merged here yet.', $action);

            return true;
        }

        Notification::make()
            ->title('Not merged')
            ->body(NotificationText::plain('"'.$loser->name.'" has '.Number::format($moved, precision: 0).' activities and deals, more than the '.Number::format($max, precision: 0).' a merge can move at once. Keep "'.$loser->name.'" instead: the other company\'s records then move to it.'))
            ->danger()
            ->send();

        $action->deselectRecordsAfterCompletion(false);
        $action->halt();

        return true;
    }

    /**
     * The activities and deals a merge moves off this company. Contacts are not counted: they are added in one write.
     */
    private static function movedRows(Company $company): int
    {
        return Activity::forOrganization($company->organization_id)->where('company_id', $company->id)->count()
            + Deal::forOrganization($company->organization_id)->where('company_id', $company->id)->count();
    }

    /**
     * The two selected companies, or null when the selection is not exactly two readable companies. "Select all"
     * across pages and a wrong count are refused before any record is fetched.
     *
     * @return Collection<int, Company>|null
     */
    private static function selectedPair(BulkAction $action, ListCompanies $livewire): ?Collection
    {
        if ($livewire->isTrackingDeselectedTableRecords || count($livewire->selectedTableRecords) !== 2) {
            return null;
        }

        $records = $action->getIndividuallyAuthorizedSelectedRecords();

        if ($records->count() !== 2 || $records->contains(fn (mixed $record): bool => ! $record instanceof Company)) {
            return null;
        }

        /** @var Collection<int, Company> $records */
        return $records->sortBy(fn (Company $company): array => [$company->created_at?->getTimestamp(), $company->id])->values();
    }

    /**
     * @param  Collection<int, Company>  $pair  Oldest first.
     * @return array<int, Radio|Section|TextEntry>
     */
    private static function fields(Collection $pair): array
    {
        $form = self::form($pair);
        [$first, $second] = [$pair[0], $pair[1]];

        $survivorRadio = Radio::make('survivor')
            ->label('Company to keep')
            ->options([$first->id => $first->name, $second->id => $second->name])
            ->descriptions([$first->id => $first->website ?? 'No website', $second->id => $second->website ?? 'No website'])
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
                    ->state('The two companies have the same values in every field.'),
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
                ->description('Only the fields where the two companies differ are listed.')
                ->schema($radios),
        ];
    }

    /**
     * The fields where the two companies differ with the text shown for each side, and the form state for each possible
     * survivor: the survivor's value, or the other company's when the survivor's is blank (the rule of the service).
     *
     * @param  Collection<int, Company>  $pair  Oldest first.
     * @return array{firstId: int, differing: array<string, array{label: string, display: array<int, string>}>, defaults: array<int, array{survivor: string, values: array<string, string>}>}
     */
    private static function form(Collection $pair): array
    {
        [$first, $second] = [$pair[0], $pair[1]];

        $fields = collect(self::FIELD_LABELS)
            ->map(fn (string $label, string $key): array => [
                'label' => $label,
                'value' => fn (Company $company): mixed => self::comparedValue($company, $key),
                'display' => fn (Company $company): ?string => self::displayAttribute($company, $key),
            ]);

        $first->customFieldDefinitions()->each(function (CompanyCustomField $field) use ($fields): void {
            $fields->put("custom.{$field->key}", [
                'label' => $field->name,
                'value' => fn (Company $company): mixed => $company->customFieldValue($field->key),
                'display' => fn (Company $company): ?string => $field->formatValue($company->customFieldValue($field->key)),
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

    /**
     * What decides whether the two companies differ in a field: the stored value, except for the address, whose text is
     * compared (two rows with the same text are the same address to the user).
     */
    private static function comparedValue(Company $company, string $key): mixed
    {
        return match ($key) {
            'address_id' => self::addressText($company),
            'industry' => $company->industry?->value,
            default => $company->getAttribute($key),
        };
    }

    private static function displayAttribute(Company $company, string $key): ?string
    {
        return match ($key) {
            'industry' => $company->industry?->getLabel(),
            'employees', 'annual_revenue' => blank($company->getAttribute($key)) ? null : Number::format((float) $company->getAttribute($key), precision: 0),
            'notes' => blank($company->notes) ? null : Str::limit($company->notes, 80),
            'owner_id' => $company->ownerLabel(),
            'company_type_id' => $company->companyTypeWithTrashed?->name,
            'address_id' => self::addressText($company),
            default => is_scalar($company->getAttribute($key)) ? (string) $company->getAttribute($key) : null,
        };
    }

    private static function addressText(Company $company): ?string
    {
        $address = $company->address;

        if ($address === null) {
            return null;
        }

        $text = implode(', ', array_filter([
            $address->street,
            trim(($address->zip ?? '').' '.($address->city ?? '')),
            $address->country,
        ], fn (?string $part): bool => ! blank($part)));

        return $text === '' ? null : $text;
    }
}
