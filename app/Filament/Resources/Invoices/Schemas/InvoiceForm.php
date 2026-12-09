<?php

namespace App\Filament\Resources\Invoices\Schemas;

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Filament\Support\RecordKeyField;
use App\Filament\Support\StateCasts\RecordKeyStateCast;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Services\Deals\DealCompany;
use App\Services\Invoices\InvoiceLedger;
use App\Services\Invoices\InvoiceLines;
use App\Services\Invoices\InvoiceNumbers;
use App\Support\LineMath;
use App\Support\LocalTime;
use App\Support\MoneyLimit;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;

class InvoiceForm
{
    private const QUANTITY_MESSAGE = 'Enter a quantity above 0 with at most 2 decimals.';

    private const UNIT_PRICE_MESSAGE = 'Enter a unit price of 0 or more with at most 2 decimals.';

    public const TAX_RATE_MESSAGE = 'Enter a tax rate from 0 to 100 with at most 2 decimals.';

    private const COMPANY_MESSAGE = 'Pick a company from the list.';

    private const BILLED_PARTY_MESSAGE = 'Pick a contact, or a company in "Bill to".';

    private const PAIR_MESSAGE = 'This contact isn\'t linked to the selected company. Pick one of its contacts or clear "Bill to".';

    private const STATUS_REFUSAL = 'Only the owner, an admin or the person who created this invoice can change its status.';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                RecordKeyField::select('company_id')
                    ->label('Bill to')
                    ->relationship(
                        'company',
                        'name',
                        fn (Builder $query, ?Invoice $record): Builder => $query
                            ->where('companies.organization_id', CurrentOrganization::find()?->id)
                            ->where(fn (Builder $query): Builder => $query
                                ->whereNull('companies.deleted_at')
                                ->when($record?->company_id, fn (Builder $query, int $companyId): Builder => $query->orWhere('companies.id', $companyId)))
                    )
                    ->getOptionLabelFromRecordUsing(fn (Company $company): string => $company->name.($company->trashed() ? ' (deleted)' : ''))
                    ->placeholder('No company')
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->disabled(fn (?Invoice $record): bool => self::isIssued($record))
                    ->helperText(fn (?Invoice $record): ?string => self::isIssued($record)
                        ? "The company billed can't change once the invoice is issued."
                        : null)
                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                        $companyId = RecordKeyStateCast::toKey($state);
                        $contactId = RecordKeyStateCast::toKey($get('contact_id'));

                        if ($companyId === null || $contactId === null) {
                            return;
                        }

                        if (! self::contactIsLinkedToCompany($contactId, $companyId)) {
                            $set('contact_id', null);
                            $set('deal_id', null);
                        }
                    })
                    ->rules([
                        fn (?Invoice $record) => Rule::exists(Company::class, 'id')->where(
                            fn ($query) => $query
                                ->where('organization_id', CurrentOrganization::find()?->id)
                                ->where(fn ($query) => $query
                                    ->whereNull('deleted_at')
                                    ->when($record?->company_id, fn ($query, int $companyId) => $query->orWhere('id', $companyId)))
                        ),
                    ])
                    ->validationMessages(['exists' => self::COMPANY_MESSAGE, 'in' => self::COMPANY_MESSAGE]),

                RecordKeyField::select('contact_id')
                    ->label('Contact')
                    ->relationship(
                        'contact',
                        'name',
                        fn (Builder $query, ?Invoice $record, Get $get): Builder => $query
                            ->where('organization_id', CurrentOrganization::find()?->id)
                            ->where(fn (Builder $query): Builder => $query
                                ->where(fn (Builder $query): Builder => $query
                                    ->whereNull('contacts.deleted_at')
                                    ->when(self::companyIdForContacts($get, $record), fn (Builder $query, int $companyId): Builder => $query
                                        ->whereIn('contacts.id', DB::table('company_contact')->where('company_id', $companyId)->select('contact_id'))))
                                ->when($record?->contact_id, fn (Builder $query, int $contactId): Builder => $query->orWhere('contacts.id', $contactId)))
                    )
                    ->getOptionLabelFromRecordUsing(fn (Contact $contact): string => $contact->name.($contact->trashed() ? ' (deleted)' : ''))
                    ->required(fn (Get $get, ?Invoice $record): bool => self::companyIdForContacts($get, $record) === null)
                    ->searchable()
                    ->preload()
                    ->live()
                    ->helperText(fn (Get $get): ?string => filled($get('company_id'))
                        ? 'Only the contacts of the selected company are listed.'
                        : null)
                    ->afterStateUpdated(function (mixed $state, Set $set, Get $get): void {
                        $set('deal_id', null);

                        if (blank($get('company_id'))) {
                            $set('company_id', self::defaultCompanyId(RecordKeyStateCast::toKey($state)));
                        }
                    })
                    ->rules([
                        fn (?Invoice $record) => Rule::exists(Contact::class, 'id')->where(
                            fn ($query) => $query
                                ->where('organization_id', CurrentOrganization::find()?->id)
                                ->where(fn ($query) => $query
                                    ->whereNull('deleted_at')
                                    ->when($record?->contact_id, fn ($query, int $contactId) => $query->orWhere('id', $contactId)))
                        ),
                        fn (Get $get, ?Invoice $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                            $message = self::pairRefusal($get, $record, $value);

                            if ($message !== null) {
                                $fail($message);
                            }
                        },
                    ])
                    ->validationMessages([
                        'required' => self::BILLED_PARTY_MESSAGE,
                        'in' => fn (Get $get, ?Invoice $record): ?string => self::pairRefusal($get, $record, $get('contact_id')),
                    ]),

                RecordKeyField::select('deal_id')
                    ->label('Deal')
                    ->nullable()
                    ->searchable()
                    ->live()
                    ->options(function (Get $get): array {
                        $contactId = $get('contact_id');
                        $currency = CurrentOrganization::find()?->currencyCode() ?? 'USD';

                        if (! $contactId) {
                            return [];
                        }

                        return Deal::query()
                            ->where('contact_id', $contactId)
                            ->orderByDesc('created_at')
                            ->get()
                            ->mapWithKeys(fn (Deal $deal): array => [
                                $deal->id => $deal->value
                                    ? "{$deal->title} — ".number_format((float) $deal->value, 2)." {$currency}"
                                    : $deal->title,
                            ])
                            ->all();
                    })
                    ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                        if (! $state) {
                            return;
                        }

                        $deal = Deal::find($state);

                        if (! $deal) {
                            return;
                        }

                        if (blank($get('company_id'))) {
                            $set('company_id', self::defaultCompanyId(RecordKeyStateCast::toKey($get('contact_id')), $deal));
                        }

                        if (self::currencyCode($get('currency')) !== self::homeCurrencyCode()) {
                            return;
                        }

                        self::fillFirstEmptyLineFromDeal($deal, $get, $set);
                    })
                    ->helperText(fn (Get $get): ?string => $get('contact_id')
                        ? null
                        : 'Select a contact first'),

                TextInput::make('invoice_number')
                    ->label('Invoice #')
                    ->default(fn (): ?string => ($organization = CurrentOrganization::find()) !== null
                        ? InvoiceNumbers::preview($organization)
                        : null)
                    ->disabled()
                    ->dehydrated(false)
                    ->helperText(fn (string $operation): ?string => $operation === 'create'
                        ? 'The final number is assigned when you save.'
                        : null),

                Select::make('currency')
                    ->label('Currency')
                    ->options(fn (?Invoice $record): array => self::currencyOptions($record))
                    ->default(fn (): string => self::homeCurrencyCode())
                    ->required()
                    ->selectablePlaceholder(false)
                    ->live()
                    ->disabled(fn (?Invoice $record): bool => self::isIssued($record))
                    ->helperText(fn (?Invoice $record): ?string => self::isIssued($record)
                        ? "The currency and exchange rate can't change once the invoice is issued."
                        : null)
                    ->afterStateUpdated(function (?string $state, Set $set): void {
                        $currency = Currency::tryFrom((string) $state);

                        if ($currency === null || $currency->value === self::homeCurrencyCode()) {
                            $set('exchange_rate', null);

                            return;
                        }

                        $set('exchange_rate', Invoice::latestExchangeRate($currency));
                    }),

                self::exchangeRateField(fn (Get $get): string => '1 '.self::currencyCode($get('currency')).' =')
                    ->visible(fn (Get $get): bool => self::currencyCode($get('currency')) !== self::homeCurrencyCode())
                    ->required(fn (Get $get): bool => self::issuesInvoice($get('status')))
                    ->disabled(fn (?Invoice $record): bool => self::isIssued($record))
                    ->afterStateHydrated(function (TextInput $component, mixed $state, ?Invoice $record): void {
                        if ($state !== null) {
                            $component->state(Invoice::trimExchangeRate((string) $state));

                            return;
                        }

                        if ($record?->status === InvoiceStatus::Draft && $record->currency->value !== self::homeCurrencyCode()) {
                            $component->state(Invoice::latestExchangeRate($record->currency));
                        }
                    }),

                Select::make('payment_terms')
                    ->label('Payment Terms')
                    ->options([
                        7 => 'Net 7',
                        14 => 'Net 14',
                        15 => 'Net 15',
                        30 => 'Net 30',
                        45 => 'Net 45',
                        60 => 'Net 60',
                        90 => 'Net 90',
                        0 => 'Due on Receipt',
                    ])
                    ->default(30)
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                        $issuedAt = $get('issued_at');

                        if (! $issuedAt || $state === null) {
                            return;
                        }

                        $set('due_at', now()->parse($issuedAt)->addDays((int) $state)->format('Y-m-d'));
                    }),

                Select::make('status')
                    ->options(fn (?Invoice $record): array => self::statusOptions($record))
                    ->default(InvoiceStatus::Draft)
                    ->required()
                    ->disabled(fn (?Invoice $record): bool => self::isSetByPayments($record))
                    ->helperText(fn (?Invoice $record): ?string => match (true) {
                        self::isSetByPayments($record) => 'Set by the payments recorded.',
                        ! self::canChangeStatus($record) => self::STATUS_REFUSAL,
                        default => null,
                    })
                    ->validationMessages(['in' => fn (?Invoice $record): ?string => self::canChangeStatus($record) ? null : self::STATUS_REFUSAL])
                    ->hiddenOn('create'),

                DatePicker::make('issued_at')
                    ->label('Issued')
                    ->default(fn (): string => LocalTime::todayDate())
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                        if (! $state) {
                            return;
                        }

                        $terms = (int) ($get('payment_terms') ?? 30);
                        $set('due_at', now()->parse($state)->addDays($terms)->format('Y-m-d'));
                    }),

                DatePicker::make('due_at')
                    ->label('Due')
                    ->required()
                    ->default(fn (): string => LocalTime::now()->addDays(30)->toDateString()),

                TextInput::make('default_tax_rate')
                    ->label('Default tax rate')
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->maxValue(100)
                    ->rules(['decimal:0,2'])
                    ->suffix('%')
                    ->default(fn (): string => (string) (CurrentOrganization::find()?->default_tax_rate ?? '0'))
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (TextInput $component, mixed $old, Get $get, Set $set) => self::moveLinesToDefaultRate($component->getRawState(), $old, $get, $set))
                    ->disabled(fn (?Invoice $record): bool => self::linesLockReason($record) !== null)
                    ->helperText(fn (?Invoice $record): string => self::linesLockReason($record) ?? 'New lines start with this rate. Lines still at the previous default follow it.')
                    ->validationMessages([
                        'required' => self::TAX_RATE_MESSAGE,
                        'numeric' => self::TAX_RATE_MESSAGE,
                        'min' => self::TAX_RATE_MESSAGE,
                        'max' => self::TAX_RATE_MESSAGE,
                        'decimal' => self::TAX_RATE_MESSAGE,
                    ]),

                Repeater::make('lines')
                    ->label('Lines')
                    ->table([
                        TableColumn::make('Description'),
                        TableColumn::make('Quantity'),
                        TableColumn::make('Unit price'),
                        TableColumn::make('Tax rate'),
                        TableColumn::make('Total'),
                    ])
                    ->schema([
                        TextInput::make('description')
                            ->hiddenLabel()
                            ->required()
                            ->maxLength(255)
                            ->validationMessages([
                                'required' => 'Enter a description.',
                                'max' => "The description can't be longer than 255 characters.",
                            ]),
                        TextInput::make('quantity')
                            ->hiddenLabel()
                            ->numeric()
                            ->required()
                            ->default('1')
                            ->rules(['gt:0', 'decimal:0,2'])
                            ->maxValue('99999999.99')
                            ->live(onBlur: true)
                            ->validationMessages([
                                'required' => self::QUANTITY_MESSAGE,
                                'numeric' => self::QUANTITY_MESSAGE,
                                'gt' => self::QUANTITY_MESSAGE,
                                'decimal' => self::QUANTITY_MESSAGE,
                                'max' => self::QUANTITY_MESSAGE,
                            ]),
                        TextInput::make('unit_price')
                            ->hiddenLabel()
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(MoneyLimit::MAX)
                            ->rules(['decimal:0,2'])
                            ->prefix(fn (Get $get): string => self::currencyCode($get('../../currency')))
                            ->live(onBlur: true)
                            ->validationMessages([
                                'required' => self::UNIT_PRICE_MESSAGE,
                                'numeric' => self::UNIT_PRICE_MESSAGE,
                                'min' => self::UNIT_PRICE_MESSAGE,
                                'decimal' => self::UNIT_PRICE_MESSAGE,
                                'max' => "The unit price can't be more than 99,999,999.99.",
                            ]),
                        TextInput::make('tax_rate')
                            ->hiddenLabel()
                            ->numeric()
                            ->nullable()
                            ->default(fn (Get $get): string => self::lineDefaultRate($get('../../default_tax_rate')))
                            ->minValue(0)
                            ->maxValue(100)
                            ->rules(['decimal:0,2'])
                            ->suffix('%')
                            ->live(onBlur: true)
                            ->validationMessages([
                                'numeric' => self::TAX_RATE_MESSAGE,
                                'min' => self::TAX_RATE_MESSAGE,
                                'max' => self::TAX_RATE_MESSAGE,
                                'decimal' => self::TAX_RATE_MESSAGE,
                            ]),
                        TextEntry::make('line_total')
                            ->hiddenLabel()
                            ->state(fn (Get $get): string => ($cents = LineMath::previewLineCents(self::numberAsString($get('quantity')), self::numberAsString($get('unit_price')))) === null
                                ? '—'
                                : number_format($cents / 100, 2)),
                    ])
                    ->defaultItems(1)
                    ->minItems(1)
                    ->maxItems(InvoiceLines::MAX_LINES)
                    ->validationMessages([
                        'min' => 'An invoice needs at least one line.',
                        'max' => 'An invoice can have at most 100 lines.',
                    ])
                    ->addActionLabel('Add line')
                    ->reorderable()
                    ->reorderableWithDragAndDrop()
                    ->reorderableWithButtons(false)
                    ->disabled(fn (?Invoice $record): bool => self::linesLockReason($record) !== null)
                    ->helperText(fn (?Invoice $record): ?string => self::linesLockReason($record))
                    ->columnSpanFull(),

                TextEntry::make('lines_subtotal')
                    ->label('Subtotal')
                    ->state(fn (Get $get, ?Invoice $record): string => self::totalsLine('subtotal', $get, $record)),

                TextEntry::make('lines_tax')
                    ->label('Tax')
                    ->state(fn (Get $get, ?Invoice $record): string => self::totalsLine('tax', $get, $record)),

                TextEntry::make('lines_total')
                    ->label('Total')
                    ->state(fn (Get $get, ?Invoice $record): string => self::totalsLine('total', $get, $record)),

                Textarea::make('tax_exempt_note')
                    ->label('VAT exempt note')
                    ->validationAttribute('VAT exempt note')
                    ->rows(2)
                    ->maxLength(500)
                    ->nullable()
                    ->columnSpanFull()
                    ->default(fn (): ?string => CurrentOrganization::find()?->tax_exempt_note)
                    ->disabled(fn (?Invoice $record): bool => self::isIssued($record))
                    ->helperText(fn (?Invoice $record): string => self::isIssued($record)
                        ? "The VAT exempt note can't change once the invoice is issued."
                        : 'Printed under the totals, e.g. when no VAT applies.')
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled(trim((string) $state)) ? trim((string) $state) : null),

                Textarea::make('notes')
                    ->rows(4)
                    ->nullable()
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The lines of the form as the service expects them: only the keys description, quantity, unit_price and tax_rate
     * are kept (browser state is forged input, so no other key such as a line tax reaches the service), the values as
     * received, except that a number becomes a string (a numeric text input hands its state over as an int or a float,
     * `NumberStateCast`; the shortest string of a validated value is exact). Anything that is not a list of lines gives no lines.
     *
     * @return list<mixed>
     */
    public static function linesForService(mixed $lines): array
    {
        if (! is_array($lines)) {
            return [];
        }

        return array_values(array_map(function (mixed $line): mixed {
            if (! is_array($line)) {
                return $line;
            }

            $line = array_intersect_key($line, array_flip(['description', 'quantity', 'unit_price', 'tax_rate']));

            foreach (['quantity', 'unit_price', 'tax_rate'] as $key) {
                if (array_key_exists($key, $line)) {
                    $line[$key] = self::numberAsString($line[$key]);
                }
            }

            return $line;
        }, $lines));
    }

    /**
     * A numeric text input hands its state over as an int or a float (`NumberStateCast`); the shortest string of a
     * validated value is exact. Any other value is returned unchanged.
     */
    private static function numberAsString(mixed $value): mixed
    {
        return is_int($value) || is_float($value) ? (string) $value : $value;
    }

    /**
     * The currency code of the current organization (USD when it has none).
     */
    public static function homeCurrencyCode(): string
    {
        return CurrentOrganization::find()?->currencyCode() ?? 'USD';
    }

    /**
     * TND, EUR and USD, the home currency when it is none of them, and the record's own currency when still missing.
     *
     * @return array<string, string>
     */
    public static function currencyOptions(?Invoice $record): array
    {
        return collect([Currency::Tnd, Currency::Eur, Currency::Usd, Currency::tryFrom(self::homeCurrencyCode()), $record?->currency])
            ->filter()
            ->unique(fn (Currency $currency): string => $currency->value)
            ->mapWithKeys(fn (Currency $currency): array => [$currency->value => $currency->getLabel()])
            ->all();
    }

    /**
     * The exchange rate input shared by the form and the "Mark as Sent" modal: home-currency units per 1 unit of the invoice currency.
     *
     * @param  Closure(): string  $prefix
     */
    public static function exchangeRateField(Closure $prefix): TextInput
    {
        return TextInput::make('exchange_rate')
            ->label('Exchange rate')
            ->numeric()
            ->maxValue('9999999999')
            ->rules(['gt:0', 'decimal:0,8'])
            ->prefix($prefix)
            ->suffix(fn (): string => self::homeCurrencyCode())
            ->helperText('Frozen when the invoice is issued.')
            ->validationMessages([
                'required' => 'Enter the exchange rate to issue an invoice in another currency.',
                'numeric' => 'The exchange rate must be a number greater than 0.',
                'gt' => 'The exchange rate must be a number greater than 0.',
                'decimal' => 'The exchange rate can have at most 8 decimal places.',
                'max' => "The exchange rate can't be more than 9,999,999,999.",
            ]);
    }

    /**
     * One money entry of the totals under the lines: the stored value when the lines are locked (issued or paid),
     * otherwise the preview of the lines typed so far.
     *
     * @param  'subtotal'|'tax'|'total'  $part
     */
    private static function totalsLine(string $part, Get $get, ?Invoice $record): string
    {
        if ($record !== null && self::linesLockReason($record) !== null) {
            return (string) $record->formatMoney(match ($part) {
                'subtotal' => $record->subtotal(),
                'tax' => $record->tax_total,
                default => $record->amount,
            });
        }

        $totals = LineMath::previewTotals(self::linesForService($get('lines')));

        return Number::currency($totals[$part] / 100, self::currencyCode($get('currency')), precision: 2);
    }

    private static function currencyCode(mixed $state): string
    {
        if ($state instanceof Currency) {
            return $state->value;
        }

        if (is_string($state) && Currency::tryFrom($state) !== null) {
            return $state;
        }

        return self::homeCurrencyCode();
    }

    /**
     * Why the lines of the invoice can't change (the same two rules as `InvoiceLines::replace()`), or null when they
     * can. The stored status and payments decide, never the form state.
     */
    private static function linesLockReason(?Invoice $record): ?string
    {
        if (self::isIssued($record)) {
            return "The lines can't change once the invoice is issued.";
        }

        if (InvoiceLedger::cents($record?->amount_paid) > 0 || ($record?->payments()->exists() ?? false)) {
            return "The lines can't change once a payment is recorded.";
        }

        return null;
    }

    /**
     * Picking a deal in the home currency fills the first line with the deal title and value, only while that line is
     * still blank; a typed line is never overwritten.
     */
    private static function fillFirstEmptyLineFromDeal(Deal $deal, Get $get, Set $set): void
    {
        $lines = (array) $get('lines');
        $key = array_key_first($lines);

        if ($key === null || ! is_array($lines[$key])) {
            return;
        }

        if (filled($lines[$key]['description'] ?? null) || filled($lines[$key]['unit_price'] ?? null)) {
            return;
        }

        $set("lines.{$key}.description", $deal->title);

        if ($deal->value) {
            $set("lines.{$key}.unit_price", $deal->value);
        }
    }

    private static function isValidRate(mixed $value): bool
    {
        $value = self::numberAsString($value);

        return is_string($value) && preg_match('/^\d{1,3}(?:\.\d{1,2})?\z/', $value) === 1 && (float) $value <= 100;
    }

    /**
     * The rate a new line starts at: the invoice's default when it is a valid rate, otherwise the organization's.
     */
    private static function lineDefaultRate(mixed $invoiceDefault): string
    {
        if (self::isValidRate($invoiceDefault)) {
            return (string) self::numberAsString($invoiceDefault);
        }

        return (string) (CurrentOrganization::find()?->default_tax_rate ?? '0');
    }

    /**
     * Whether two rate states are the same rate (blank, null or missing count as 0; a non-scalar is never the same).
     */
    private static function isSameRate(mixed $first, mixed $second): bool
    {
        $first = $first === null || $first === '' ? 0 : $first;
        $second = $second === null || $second === '' ? 0 : $second;

        if (! is_numeric($first) || ! is_numeric($second)) {
            return false;
        }

        return (int) round((float) $first * 100) === (int) round((float) $second * 100);
    }

    /**
     * The company to bill by default: the deal's live company when the contact is linked to it, else the only live
     * company of the contact; null when there is none, several, or no contact.
     */
    public static function defaultCompanyId(?int $contactId, ?Deal $deal = null): ?int
    {
        if ($contactId === null) {
            return null;
        }

        $dealCompanyId = $deal?->company?->id;

        if ($dealCompanyId !== null && self::contactIsLinkedToCompany($contactId, $dealCompanyId)) {
            return $dealCompanyId;
        }

        return DealCompany::defaultIdFor($contactId);
    }

    /**
     * The company the contact list and the pair rule use: the stored company once the invoice is issued (the field is
     * locked and the browser's value is ignored), else the one picked in the form.
     */
    private static function companyIdForContacts(Get $get, ?Invoice $record): ?int
    {
        return self::isIssued($record) ? $record->company_id : RecordKeyStateCast::toKey($get('company_id'));
    }

    /**
     * The refusal of a contact that is not linked to the company the invoice is billed to, null when the pair is fine
     * (no company, no readable contact, the pair already stored on the record, or a linked contact).
     */
    private static function pairRefusal(Get $get, ?Invoice $record, mixed $value): ?string
    {
        $companyId = self::companyIdForContacts($get, $record);
        $contactId = RecordKeyStateCast::toKey($value);

        if ($companyId === null || $contactId === null) {
            return null;
        }

        if ($record !== null && $record->company_id === $companyId && $record->contact_id === $contactId) {
            return null;
        }

        return self::contactIsLinkedToCompany($contactId, $companyId) ? null : self::PAIR_MESSAGE;
    }

    private static function contactIsLinkedToCompany(int $contactId, int $companyId): bool
    {
        return DB::table('company_contact')->where('company_id', $companyId)->where('contact_id', $contactId)->exists();
    }

    /**
     * Changing the invoice's default moves the lines that were still at the previous default to the new one; lines at
     * another rate are kept. The new default is the raw text of the field (the cast state turns `abc` into 0 and `1e1`
     * into 10); an invalid one, an array included, moves nothing.
     */
    private static function moveLinesToDefaultRate(mixed $state, mixed $old, Get $get, Set $set): void
    {
        if (! self::isValidRate($state)) {
            return;
        }

        foreach ((array) $get('lines') as $key => $line) {
            if (is_array($line) && self::isSameRate($line['tax_rate'] ?? null, $old)) {
                $set("lines.{$key}.tax_rate", self::numberAsString($state));
            }
        }
    }

    private static function issuesInvoice(mixed $status): bool
    {
        $status = $status instanceof InvoiceStatus ? $status : InvoiceStatus::tryFrom((string) (is_scalar($status) ? $status : ''));

        return in_array($status, [InvoiceStatus::Sent, InvoiceStatus::Paid, InvoiceStatus::Partial, InvoiceStatus::Overdue], true);
    }

    private static function isIssued(?Invoice $record): bool
    {
        return $record !== null && $record->status !== InvoiceStatus::Draft;
    }

    /**
     * The statuses a person can pick: Paid and Partial are set by the payments recorded, so they are only offered (and
     * the field locked) when the payments decide the status of the invoice. A person who may not change the status
     * (only the owner, admins and the invoice's creator may) is offered the stored status alone.
     *
     * @return array<string, string>
     */
    private static function statusOptions(?Invoice $record): array
    {
        if ($record !== null && ! self::canChangeStatus($record)) {
            return [$record->status->value => $record->status->getLabel()];
        }

        return collect(InvoiceStatus::cases())
            ->reject(fn (InvoiceStatus $status): bool => ! self::isSetByPayments($record) && in_array($status, [InvoiceStatus::Paid, InvoiceStatus::Partial], true))
            ->mapWithKeys(fn (InvoiceStatus $status): array => [$status->value => $status->getLabel()])
            ->all();
    }

    /**
     * Whether the signed-in user may change the status of the invoice (the `changeStatus` ability); always true on
     * create, where the status field is hidden and forced to Draft.
     */
    private static function canChangeStatus(?Invoice $record): bool
    {
        return $record === null || (Auth::user()?->can('changeStatus', $record) ?? false);
    }

    /**
     * Whether the payments recorded decide the status of the invoice: it is Paid or Partial, or it holds money (such as
     * a cancelled invoice not fully refunded), so a person can't move it to a status that contradicts its ledger.
     */
    private static function isSetByPayments(?Invoice $record): bool
    {
        return in_array($record?->status, [InvoiceStatus::Paid, InvoiceStatus::Partial], true)
            || InvoiceLedger::cents($record?->amount_paid) > 0;
    }
}
