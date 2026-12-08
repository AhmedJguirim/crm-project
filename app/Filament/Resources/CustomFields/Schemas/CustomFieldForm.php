<?php

namespace App\Filament\Resources\CustomFields\Schemas;

use App\Exceptions\UsedInSegmentsException;
use App\Filament\Support\CustomFields\CustomFieldDefinitionFields;
use App\Models\CustomField;
use App\Services\ContactExportWriter;
use App\Services\ContactImportService;
use App\Services\Segments\SegmentUsage;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class CustomFieldForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->unique(CustomField::class, 'name', ignoreRecord: true, modifyRuleUsing: function ($rule) {
                        return $rule->where('organization_id', CurrentOrganization::get()->id);
                    })
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $reserved = [...ContactImportService::RESERVED_COLUMNS, ...ContactImportService::FAILED_ROWS_META_COLUMNS, ...ContactExportWriter::COLUMNS];

                        $name = mb_strtolower(trim((string) $value));

                        if (in_array($name, $reserved, true) || preg_match('/^company\s*:/u', $name) === 1) {
                            $fail('This name is used by the import. Choose another name.');
                        }
                    })
                    ->validationMessages(['unique' => CustomFieldDefinitionFields::nameTakenMessage()])
                    ->helperText('A descriptive name for this custom field'),

                CustomFieldDefinitionFields::key(),

                CustomFieldDefinitionFields::type(),

                CustomFieldDefinitionFields::options()
                    ->rule(fn (?CustomField $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if ($record === null) {
                            return;
                        }

                        $keptValues = collect($value)->pluck('value')->map(fn (mixed $optionValue): string => (string) $optionValue)->all();
                        $removedUsedOptions = array_diff_key(SegmentUsage::usedOptionValues($record), array_flip($keptValues));

                        if ($removedUsedOptions !== []) {
                            $fail(UsedInSegmentsException::cannotRemoveOptions($record, $removedUsedOptions)->getMessage());
                        }
                    })
                    ->rule(CustomFieldDefinitionFields::optionsInUseRule()),

                Toggle::make('unique')
                    ->label('Unique Value')
                    ->validationAttribute('Unique Value')
                    ->helperText('Require unique values for this field across all contacts')
                    ->visible(fn (Get $get): bool => ! in_array($get('type'), ['boolean', 'money'], true))
                    ->default(false),

                Toggle::make('required')
                    ->label('Required')
                    ->helperText("Contacts can't be saved from the contact form without a value. Existing contacts keep their data until someone edits them.")
                    ->default(false),
                // TODO: make ordering more effective
                Select::make('position')
                    ->label('Position')
                    ->options(function ($record) {
                        $fields = CustomField::where('organization_id', CurrentOrganization::get()->id)
                            ->when($record, fn ($query) => $query->where('id', '!=', $record->id))
                            ->orderBy('order')
                            ->get();

                        $options = [
                            'beginning' => 'At the beginning',
                            'end' => 'At the end',
                        ];

                        foreach ($fields as $field) {
                            $options["after_{$field->id}"] = "After: {$field->name}";
                        }

                        return $options;
                    })
                    ->default('end')
                    ->helperText('Where to place this field in the list'),
            ]);
    }
}
