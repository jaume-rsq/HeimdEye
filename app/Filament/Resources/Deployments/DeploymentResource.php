<?php

namespace App\Filament\Resources\Deployments;

use App\Filament\Resources\Deployments\Pages\ListDeployments;
use App\Filament\Resources\Deployments\Pages\ManageDeploymentTargets;
use App\Filament\Resources\Deployments\Tables\DeploymentsTable;
use App\Models\Deployment;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Desplegaments: una acció aplicada a uns alumnes fins que tots estiguin bé. Es creen des del botó
 * Executar d'una acció (casella «Fins que tots estiguin bé»).
 */
class DeploymentResource extends Resource
{
    protected static ?string $model = Deployment::class;

    protected static ?string $slug = 'desplegaments';

    protected static ?string $modelLabel = 'desplegament';

    protected static ?string $pluralModelLabel = 'desplegaments';

    protected static string|UnitEnum|null $navigationGroup = 'Accions';

    protected static ?string $navigationLabel = 'Desplegaments';

    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return DeploymentsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeployments::route('/'),
            'view' => ManageDeploymentTargets::route('/{record}'),
        ];
    }
}
