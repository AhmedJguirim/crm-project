<?php

namespace App\Filament\Resources\Companies\Pages;

use App\Enums\ImportMode;
use App\Filament\Actions\ExportCompaniesAction;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use App\Jobs\ProcessCompanyImportJob;
use App\Services\CompanyImportTemplate;
use App\Services\ContactImportFileReader;
use App\Services\Imports\ImportCellParser;
use App\Services\Imports\ImportFileIsNotBinary;
use App\Support\NotificationText;
use App\Support\Security\SecurityLog;
use App\Support\Security\UploadIsVirusFree;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Tenancy\ImportExportLimits;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

class ListCompanies extends ListRecords
{
    use ResolvesReadableTableRecordKeys;
    use SanitizesTableSearch;

    protected static string $resource = CompanyResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All companies'),
            'mine' => Tab::make('My companies')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('owner_id', Auth::id())),
        ];
    }

    protected function getHeaderActions(): array
    {
        $maximumSize = Number::fileSize(ContactImportFileReader::MAX_UPLOAD_KILOBYTES * 1024);

        return [
            Action::make('downloadTemplate')
                ->authorize('viewAny')
                ->label('Download Excel Template')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => response()
                    ->download(
                        CompanyImportTemplate::forOrganization(CurrentOrganization::get()->id)->writeXlsx(),
                        'companies-import-template.xlsx',
                        ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
                    )
                    ->deleteFileAfterSend()),

            Action::make('importCompanies')
                ->authorize('import')
                ->label('Import Excel')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->modalHeading('Import companies')
                ->schema([
                    Radio::make('mode')
                        ->label('What should the import do?')
                        ->options(ImportMode::class)
                        ->descriptions(collect(ImportMode::cases())->mapWithKeys(fn (ImportMode $mode): array => [$mode->value => $mode->describeFor('company', 'companies')])->all())
                        ->default(ImportMode::CreateOnly)
                        ->helperText('Update modes match each row by its "id" column (from an exported file) or, when the id is blank, by its name and website. A blank cell keeps the current value and "-" clears it. Without an id, the name and website only find the company and are not changed.')
                        ->required(),
                    FileUpload::make('file')
                        ->label('File')
                        ->helperText('CSV or Excel (.xlsx). Comma- or semicolon-separated CSV files are accepted. The first row must contain the column headers — use the Excel template for the expected columns. Separate several multi-select values with "'.ImportCellParser::MULTI_VALUE_SEPARATOR.'". Write dates as dd-mm-yyyy (or yyyy-mm-dd). A company that already exists is not updated in "Create only" mode. Up to '.$maximumSize.' and '.number_format(ContactImportFileReader::MAX_DATA_ROWS).' rows.')
                        ->rule(new ImportFileIsNotBinary)
                        ->rule(new UploadIsVirusFree('company_import'))
                        ->acceptedFileTypes([
                            'text/csv',
                            'application/csv',
                            'text/plain',
                            'application/vnd.ms-excel',
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        ])
                        ->maxSize(ContactImportFileReader::MAX_UPLOAD_KILOBYTES)
                        ->validationMessages(['mimetypes' => 'Upload a CSV or an Excel (.xlsx) file.', 'max' => "This file is too large: the maximum is {$maximumSize}. Tip: save it as .xlsx, which is much smaller than CSV."])
                        ->disk('local')
                        ->directory('company-imports')
                        ->visibility('private')
                        ->required(),
                ])
                ->action(function (array $data) {
                    $path = $data['file'];

                    if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['csv', 'txt', 'xlsx'], true)) {
                        Storage::disk('local')->delete($path);

                        Notification::make()
                            ->danger()
                            ->title('Unsupported file type')
                            ->body('Upload a CSV or an Excel (.xlsx) file.')
                            ->send();

                        return;
                    }

                    $orgId = CurrentOrganization::get()->id;
                    $userId = auth()->id();
                    $slot = (string) Str::uuid();
                    $refusal = ImportExportLimits::claim(ImportExportLimits::IMPORTS, $orgId, $userId, $slot);

                    if ($refusal !== null) {
                        Storage::disk('local')->delete($path);

                        Notification::make()
                            ->danger()
                            ->title('Import not queued')
                            ->body(NotificationText::plain($refusal))
                            ->send();

                        return;
                    }

                    $mode = ImportMode::fromState($data['mode'] ?? ImportMode::CreateOnly);

                    dispatch((new ProcessCompanyImportJob($path, $orgId, $userId, $mode))->holdingSlot(ImportExportLimits::IMPORTS, $slot));

                    SecurityLog::info('data.import_queued', auth()->user(), [
                        'list' => 'companies',
                        'mode' => $mode->value,
                    ]);

                    Notification::make()
                        ->success()
                        ->title('Import queued')
                        ->body('Your file is being processed. You will receive a notification when complete.')
                        ->send();
                }),

            ExportCompaniesAction::forList(),

            CreateAction::make(),
        ];
    }
}
