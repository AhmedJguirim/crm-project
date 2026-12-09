<?php

namespace App\Filament\Support\StateCasts;

use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Components\StateCasts\DateTimeStateCast;

/**
 * Filament's date-picker state cast, made safe for forged state (BUG-43): an array or an object other than a date counts as empty instead of crashing the page, and a string whose calendar day doesn't exist (`2026-02-30`) counts as empty instead of rolling over to the next month (BUG-48), and a string Carbon can't read (`not-a-date`) counts as empty in `get()` as in `set()`, so a live picker never throws on it (BUG-114), and a number or a boolean (a forged JSON update) counts as empty instead of reaching Carbon, which throws a TypeError on a huge one (BUG-115). Bound in AppServiceProvider, so every DatePicker and DateTimePicker uses it. Filament validates the raw Livewire value, not the cast one, and Laravel's date rules throw a TypeError on a forged number, so `registerValidationGuard()` also empties such a state before validation on every picker.
 */
final class ScalarDateTimeStateCast extends DateTimeStateCast
{
    private const string UNREADABLE_FOR_VALIDATION = 'not-a-date';

    public function get(mixed $state): ?string
    {
        if (! self::isCastable($state)) {
            return null;
        }

        try {
            return parent::get($state);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    public function set(mixed $state): ?string
    {
        return self::isCastable($state) ? parent::set($state) : null;
    }

    /**
     * Adds to every DatePicker and DateTimePicker a state mutation for validation that turns anything other than `null`,
     * a string or a Carbon date into a string no date rule can read, so Laravel's date rules (`after_or_equal`, `min`/`max`
     * dates) never see a forged number, boolean or array (they throw a TypeError on a huge number) and the field's own
     * `date` rule refuses it with a validation error, as it did for an array before (BUG-115). Only the copy that is
     * validated changes; nothing is saved from it. A picker must not
     * call `mutateStateForValidationUsing()` itself: it would replace this one.
     */
    public static function registerValidationGuard(): void
    {
        DateTimePicker::configureUsing(fn (DateTimePicker $component): DateTimePicker => $component
            ->mutateStateForValidationUsing(fn (mixed $state): mixed => self::isReadableType($state) ? $state : self::UNREADABLE_FOR_VALIDATION));
    }

    /**
     * Whether the state is of a type a date picker can hold: `null`, a string or a Carbon date.
     */
    private static function isReadableType(mixed $state): bool
    {
        return $state === null || is_string($state) || $state instanceof CarbonInterface;
    }

    /**
     * Whether Filament's cast can read the state: only `null`, a string or a Carbon date is castable. An array, another object, a number or a boolean (a forged URL or Livewire update) is not,
     * and neither is a string that starts like a `Y-m-d` date whose day doesn't exist, which Carbon would roll over.
     */
    private static function isCastable(mixed $state): bool
    {
        if (is_string($state) && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $state, $parts) === 1 && ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return false;
        }

        return self::isReadableType($state);
    }
}
