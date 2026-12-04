<?php

namespace App\Filament\Resources\EmailTemplates\Pages;

use App\Filament\Resources\EmailTemplates\EmailTemplateResource;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use App\Models\EmailTemplate;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;

class ManageEmailTemplates extends ManageRecords
{
    use ResolvesReadableTableRecordKeys;
    use SanitizesTableSearch;

    protected static string $resource = EmailTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->authorize('create')
                ->label('New template')
                ->modalHeading('New email template')
                ->modalWidth(Width::ThreeExtraLarge)
                ->createAnother(false)
                ->successNotificationTitle('Email template added')
                ->before(function (CreateAction $action): void {
                    $count = EmailTemplate::query()->forOrganization(CurrentOrganization::get()->getKey())->count();

                    if ($count < EmailTemplate::MAX_PER_ORGANIZATION) {
                        return;
                    }

                    Notification::make()
                        ->danger()
                        ->title('Email template not added')
                        ->body('This organization already has 100 email templates. Delete one you no longer use, then add the new one.')
                        ->send();

                    $action->halt();
                }),
        ];
    }
}
