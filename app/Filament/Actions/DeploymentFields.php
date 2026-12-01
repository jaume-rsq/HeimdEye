<?php

namespace App\Filament\Actions;

use App\Models\Deployment;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Carbon;

/** Camps d'interval i límit d'un desplegament (en crear-lo i en canviar-lo). */
class DeploymentFields
{
    public static function fields(): array
    {
        return [
            TextInput::make('cada')->label('Reintentar cada')->numeric()->integer()->minValue(1)->required(),
            Select::make('unitat')->label('Unitat')->options(['min' => 'minuts', 'h' => 'hores'])->selectablePlaceholder(false)->required(),
            DateTimePicker::make('fins_a')->label('Fins a')->seconds(false)->helperText('Buit: sense límit.'),
        ];
    }

    /** @return array<string, mixed> per defecte: cada hora durant 7 dies */
    public static function fill(?Deployment $deployment = null): array
    {
        if ($deployment === null) {
            return ['cada' => 1, 'unitat' => 'h', 'fins_a' => now()->addDays(7)->startOfMinute()];
        }
        $hours = $deployment->cada_min % 60 === 0;

        return [
            'cada' => $hours ? intdiv($deployment->cada_min, 60) : $deployment->cada_min,
            'unitat' => $hours ? 'h' : 'min',
            'fins_a' => $deployment->fins_a,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function minutes(array $data): int
    {
        return (int) $data['cada'] * (($data['unitat'] ?? 'h') === 'h' ? 60 : 1);
    }

    /** @param  array<string, mixed>  $data */
    public static function until(array $data): ?Carbon
    {
        return filled($data['fins_a'] ?? null) ? Carbon::parse($data['fins_a']) : null;
    }
}
