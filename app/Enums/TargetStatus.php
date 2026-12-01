<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/** Estat d'un alumne (els seus equips) dins un desplegament. */
enum TargetStatus: string implements HasColor, HasIcon, HasLabel
{
    case Pending = 'pendent';
    case Running = 'en_marxa';
    case Done = 'be';
    case Failing = 'fallant';
    case Excluded = 'exclos';

    /** Compta per tancar el desplegament: ja està bé o el professor l'ha tret. */
    public function isSettled(): bool
    {
        return in_array($this, [self::Done, self::Excluded], true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'pendent',
            self::Running => 'en marxa',
            self::Done => 'bé',
            self::Failing => 'fallant',
            self::Excluded => 'exclòs',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending, self::Excluded => 'gray',
            self::Running => 'info',
            self::Done => 'success',
            self::Failing => 'danger',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Pending => Heroicon::OutlinedClock,
            self::Running => Heroicon::OutlinedArrowPath,
            self::Done => Heroicon::OutlinedCheckCircle,
            self::Failing => Heroicon::OutlinedXCircle,
            self::Excluded => Heroicon::OutlinedMinusCircle,
        };
    }
}
