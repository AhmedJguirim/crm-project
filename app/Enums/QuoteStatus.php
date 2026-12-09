<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

enum QuoteStatus: string implements HasColor, HasIcon, HasLabel
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Expired = 'expired';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Sent => 'Sent',
            self::Accepted => 'Accepted',
            self::Declined => 'Declined',
            self::Expired => 'Expired',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Sent => 'info',
            self::Accepted => 'success',
            self::Declined => 'danger',
            self::Expired => 'warning',
        };
    }

    public function getIcon(): string|BackedEnum|Htmlable|null
    {
        return match ($this) {
            self::Draft => Heroicon::OutlinedDocument,
            self::Sent => Heroicon::OutlinedPaperAirplane,
            self::Accepted => Heroicon::OutlinedCheckCircle,
            self::Declined => Heroicon::OutlinedXCircle,
            self::Expired => Heroicon::OutlinedClock,
        };
    }

    /**
     * Whether a quote with this status may be moved to the status by a status action.
     */
    public function canMoveTo(self $to): bool
    {
        $allowed = match ($this) {
            self::Draft => [self::Sent],
            self::Sent => [self::Accepted, self::Declined, self::Expired, self::Draft],
            self::Accepted => [self::Declined, self::Draft],
            self::Declined => [self::Accepted, self::Draft],
            self::Expired => [self::Accepted, self::Declined, self::Draft],
        };

        return in_array($to, $allowed, true);
    }
}
