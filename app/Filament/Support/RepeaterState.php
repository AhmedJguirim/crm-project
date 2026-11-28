<?php

namespace App\Filament\Support;

use App\Support\Security\SecurityLog;
use Filament\Forms\Components\Repeater;

/**
 * A forged state that is not a list of items is refused on every repeater and logged. The browser sends a repeater's
 * state; Filament renders it with `array_map()`, so a string or a number in it ended in a 500 on the next render. The
 * state is emptied as it arrives, before the page renders, so the form's own rules (such as "at least one item") answer
 * with a validation error.
 */
final class RepeaterState
{
    public const string GUARD = 'repeater_state';

    /**
     * Adds the check to every repeater of the app. It only appends a callback, so a repeater's own
     * `afterStateUpdated()` keeps working.
     */
    public static function register(): void
    {
        Repeater::configureUsing(fn (Repeater $component): Repeater => $component
            ->afterStateUpdated(function (Repeater $component): void {
                $state = $component->getRawState();

                if ($state === null || is_array($state)) {
                    return;
                }

                SecurityLog::forgedValue(self::GUARD);

                $component->rawState([]);
            }));
    }
}
