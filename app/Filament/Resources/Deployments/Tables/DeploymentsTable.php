<?php

namespace App\Filament\Resources\Deployments\Tables;

use App\Enums\DeploymentStatus;
use App\Filament\Resources\Deployments\DeploymentResource;
use App\Models\Deployment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DeploymentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['action.module', 'contextModule', 'createdBy', 'targets']))
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (Deployment $record) => DeploymentResource::getUrl('view', ['record' => $record]))
            ->poll('30s')
            ->columns([
                TextColumn::make('action.nom')
                    ->label('Acció')
                    ->description(fn (Deployment $record) => $record->contextModule ? 'Biblioteca → '.$record->contextModule->codi : $record->action?->module?->codi)
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('estat')
                    ->badge()
                    ->sortable(),
                TextColumn::make('progres')
                    ->label('Alumnes bé')
                    ->state(fn (Deployment $record) => $record->progressLabel())
                    ->tooltip('Alumnes bé / alumnes que compten (sense els exclosos)'),
                TextColumn::make('intents')
                    ->label('Intents')
                    ->numeric(),
                TextColumn::make('cada_min')
                    ->label('Cada')
                    ->formatStateUsing(fn (Deployment $record) => $record->intervalLabel()),
                TextColumn::make('proper_intent_a')
                    ->label('Proper intent')
                    ->dateTime('d/m H:i')
                    ->placeholder('—'),
                TextColumn::make('fins_a')
                    ->label('Fins a')
                    ->dateTime('d/m H:i')
                    ->placeholder('sense límit'),
                TextColumn::make('createdBy.nom')
                    ->label('Creat per')
                    ->description(fn (Deployment $record) => $record->created_at?->format('d/m H:i'))
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('estat')
                    ->options(DeploymentStatus::class)
                    ->default(DeploymentStatus::Running->value),
            ]);
    }
}
