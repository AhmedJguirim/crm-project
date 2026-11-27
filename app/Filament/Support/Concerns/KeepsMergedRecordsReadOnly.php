<?php

namespace App\Filament\Support\Concerns;

use App\Support\MergedRecordText;
use App\Support\NotificationText;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Makes an `EditRecord` page of a model with `merged_into_id` (contacts, companies) read-only for a merged record
 * (FEAT-156). The page still opens for anyone who can view the record, with a disabled form, no save button and a line
 * pointing to the survivor; a save sent anyway (forged, or from a tab opened before the merge) is refused with a
 * notification and writes nothing. A live record behaves as before.
 */
trait KeepsMergedRecordsReadOnly
{
    protected function isShowingMergedRecord(): bool
    {
        return $this->getRecord()->getAttribute('merged_into_id') !== null;
    }

    protected function authorizeAccess(): void
    {
        if (! $this->isShowingMergedRecord()) {
            parent::authorizeAccess();

            return;
        }

        abort_unless(static::getResource()::canView($this->getRecord()), 403);
    }

    public function form(Schema $schema): Schema
    {
        return parent::form($schema)->disabled(fn (): bool => $this->isShowingMergedRecord());
    }

    /**
     * @return array<Action|ActionGroup>
     */
    protected function getFormActions(): array
    {
        if ($this->isShowingMergedRecord()) {
            return [];
        }

        return parent::getFormActions();
    }

    protected function beforeValidate(): void
    {
        if (! $this->isShowingMergedRecord()) {
            return;
        }

        $record = $this->getRecord();
        $survivorName = MergedRecordText::finalSurvivor($record)?->name ?? 'another record';

        Notification::make()
            ->danger()
            ->title('Not saved')
            ->body(NotificationText::plain("{$record->getAttribute('name')} was merged into {$survivorName} and can't be edited."))
            ->send();

        $this->halt();
    }

    public function getSubheading(): string|Htmlable|null
    {
        if (! $this->isShowingMergedRecord()) {
            return parent::getSubheading();
        }

        $survivorName = MergedRecordText::finalSurvivor($this->getRecord())?->name;

        return $survivorName === null
            ? 'This record was merged and is read-only.'
            : "Merged into {$survivorName}. This record is read-only.";
    }
}
