<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

enum OutboundEmailStatus: string implements HasColor, HasIcon, HasLabel
{
    case Queued = 'queued';
    case Sent = 'sent';
    case Cancelled = 'cancelled';
    case Failed = 'failed';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::Sent => 'Sent',
            self::Cancelled => 'Not sent',
            self::Failed => 'Failed',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Queued => 'gray',
            self::Sent => 'success',
            self::Cancelled => 'warning',
            self::Failed => 'danger',
        };
    }

    public function getIcon(): string|BackedEnum|Htmlable|null
    {
        return match ($this) {
            self::Queued => Heroicon::OutlinedClock,
            self::Sent => Heroicon::OutlinedPaperAirplane,
            self::Cancelled => Heroicon::OutlinedNoSymbol,
            self::Failed => Heroicon::OutlinedExclamationTriangle,
        };
    }
}
