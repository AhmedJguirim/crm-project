<?php

namespace App\Filament\Resources\Contacts\Pages;

use App\Filament\Actions\EraseContactAction;
use App\Filament\Actions\MergeContactsAction;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Support\Concerns\KeepsMergedRecordsReadOnly;
use App\Filament\Support\CustomFields\HandlesDuplicateCustomFieldValues;
use App\Jobs\ResyncContactSegments;
use App\Models\Contact;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;

/**
 * @method Contact getRecord()
 */
class EditContact extends EditRecord
{
    use HandlesDuplicateCustomFieldValues;
    use KeepsMergedRecordsReadOnly;

    protected static string $resource = ContactResource::class;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->haltOnDuplicateCustomFieldValue(fn (): Model => parent::handleRecordUpdate($record, $data));
    }

    protected function getHeaderActions(): array
    {
        return [
            MergeContactsAction::mergedIntoLink(),
            DeleteAction::make()
                ->requiresConfirmation()
                ->modalHeading('Delete Contact')
                ->modalDescription('Are you sure you want to delete this contact? You can restore it later.')
                ->modalSubmitActionLabel('Delete'),
            RestoreAction::make(),
            EraseContactAction::make(),
        ];
    }

    /**
     * Re-evaluate segments once relationships (tags, companies) have been saved too. ContactObserver already queued a
     * resync when the contact row was saved; ResyncContactSegments is unique per contact until processed, so this
     * second dispatch only matters when the first one already ran.
     */
    protected function afterSave(): void
    {
        ResyncContactSegments::dispatchForContacts($this->getRecord()->organization_id, [$this->getRecord()->getKey()]);
    }
}
