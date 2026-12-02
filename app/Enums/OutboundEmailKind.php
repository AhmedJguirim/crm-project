<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

enum OutboundEmailKind: string implements HasColor, HasIcon, HasLabel
{
    case Invoice = 'invoice';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Invoice => 'Invoice',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Invoice => 'gray',
        };
    }

    public function getIcon(): string|BackedEnum|Htmlable|null
    {
        return match ($this) {
            self::Invoice => Heroicon::OutlinedDocumentText,
        };
    }
}
