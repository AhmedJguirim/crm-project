<?php

namespace App\Filament\Resources\EmailTemplates\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class EmailTemplatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('subject')
                    ->searchable()
                    ->limit(60),

                TextColumn::make('updated_at')
                    ->label('Last changed')
                    ->dateTime('M j, Y')
                    ->sortable(),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make()
                    ->modalWidth(Width::ThreeExtraLarge)
                    ->successNotificationTitle('Email template saved'),
                DeleteAction::make()
                    ->modalDescription('The template is deleted for everyone in the organization. Emails already sent are not changed.')
                    ->successNotificationTitle('Email template deleted'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('No email templates yet')
            ->emptyStateDescription('Save the emails you send often, for example a follow-up after a meeting. Merge fields such as {{contact.first_name}} are filled in when the email is written.')
            ->emptyStateIcon(Heroicon::OutlinedEnvelope);
    }
}
