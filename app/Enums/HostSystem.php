<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Sistema d'un tipus d'equip i, a la biblioteca, d'una acció o un check: en llançar-los només
 * surten els tipus d'equip del mateix sistema (o sense sistema).
 */
enum HostSystem: string implements HasLabel
{
    case Windows = 'windows';
    case Linux = 'linux';
    case Mikrotik = 'mikrotik';

    public function getLabel(): string
    {
        return match ($this) {
            self::Windows => 'Windows',
            self::Linux => 'Linux',
            self::Mikrotik => 'MikroTik',
        };
    }

    /** Un tipus d'equip va bé per a un element si un dels dos no diu sistema o si coincideixen. */
    public static function fits(?self $element, ?self $hostType): bool
    {
        return $element === null || $hostType === null || $element === $hostType;
    }
}
