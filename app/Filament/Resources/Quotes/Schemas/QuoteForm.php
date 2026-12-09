<?php

namespace App\Filament\Resources\Quotes\Schemas;

use App\Enums\QuoteStatus;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Quote;
use App\Services\Quotes\QuoteNumbers;
use App\Support\LocalTime;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class QuoteForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                BillingDocumentFields::companySelect(
                    fn (?Quote $record): bool => self::isSent($record),
                    "The company billed can't change once the quote is sent.",
                ),

                BillingDocumentFields::contactSelect(fn (?Quote $record): bool => self::isSent($record)),

                BillingDocumentFields::dealSelect(),

                TextInput::make('quote_number')
                    ->label('Quote #')
                    ->default(fn (): ?string => ($organization = CurrentOrganization::find()) !== null
                        ? QuoteNumbers::preview($organization)
                        : null)
                    ->disabled()
                    ->dehydrated(false)
                    ->helperText(fn (string $operation): ?string => $operation === 'create'
                        ? 'The final number is assigned when you save.'
                        : null),

                Select::make('currency')
                    ->label('Currency')
                    ->options(fn (?Quote $record): array => BillingDocumentFields::currencyOptions($record))
                    ->default(fn (): string => BillingDocumentFields::homeCurrencyCode())
                    ->required()
                    ->selectablePlaceholder(false)
                    ->live()
                    ->disabled(fn (?Quote $record): bool => self::isSent($record))
                    ->helperText(fn (?Quote $record): ?string => self::isSent($record)
                        ? "The currency can't change once the quote is sent."
                        : null),

                DatePicker::make('issued_at')
                    ->label('Issued')
                    ->default(fn (): string => LocalTime::todayDate())
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                        $date = LocalTime::filterDate($state);

                        if ($date === null) {
                            return;
                        }

                        $set('valid_until', CarbonImmutable::createFromFormat('!Y-m-d', $date)->addDays(30)->toDateString());
                    }),

                DatePicker::make('valid_until')
                    ->label('Valid until')
                    ->default(fn (): string => LocalTime::now()->addDays(30)->toDateString())
                    ->required()
                    ->afterOrEqual('issued_at')
                    ->validationMessages(['after_or_equal' => "The valid until date can't be before the issue date."]),

                BillingDocumentFields::defaultTaxRateInput(fn (?Quote $record): ?string => self::linesLockReason($record)),

                BillingDocumentFields::linesRepeater('quote', fn (?Quote $record): ?string => self::linesLockReason($record)),

                ...BillingDocumentFields::totalsEntries(fn (?Quote $record): ?string => self::linesLockReason($record)),

                Textarea::make('tax_exempt_note')
                    ->label('VAT exempt note')
                    ->validationAttribute('VAT exempt note')
                    ->rows(2)
                    ->maxLength(500)
                    ->nullable()
                    ->columnSpanFull()
                    ->default(fn (): ?string => CurrentOrganization::find()?->tax_exempt_note)
                    ->disabled(fn (?Quote $record): bool => self::isSent($record))
                    ->helperText(fn (?Quote $record): string => self::isSent($record)
                        ? "The VAT exempt note can't change once the quote is sent."
                        : 'Printed under the totals, e.g. when no VAT applies.')
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled(trim((string) $state)) ? trim((string) $state) : null),

                Textarea::make('notes')
                    ->rows(4)
                    ->nullable()
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Why the lines of the quote can't change (the same rule as `QuoteLines::replace()`), or null when they can. The
     * stored status decides, never the form state.
     */
    private static function linesLockReason(?Quote $record): ?string
    {
        return self::isSent($record) ? "The lines can't change once the quote is sent." : null;
    }

    private static function isSent(?Quote $record): bool
    {
        return $record !== null && $record->status !== QuoteStatus::Draft;
    }
}
