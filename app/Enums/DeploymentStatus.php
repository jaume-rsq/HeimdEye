<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Estat d'un desplegament: una acció aplicada a uns alumnes fins que tots estiguin bé. */
enum DeploymentStatus: string implements HasColor, HasLabel
{
    case Running = 'en_curs';
    case Completed = 'completat';
    case Stopped = 'aturat';
    case LimitReached = 'limit';

    public function isFinished(): bool
    {
        return $this !== self::Running;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Running => 'en curs',
            self::Completed => 'completat',
            self::Stopped => 'aturat',
            self::LimitReached => 'límit assolit',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Running => 'info',
            self::Completed => 'success',
            self::Stopped => 'gray',
            self::LimitReached => 'warning',
        };
    }
}
