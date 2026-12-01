<?php

namespace App\Filament\Resources\ActionRuns\Tables;

use App\Enums\ActionStatus;
use App\Enums\RunOrigin;
use App\Filament\Support\ScopeFilters;
use App\Models\Action as ActionModel;
use App\Models\ActionRun;
use App\Models\RunBatch;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Historial d'execucions d'accions: global (totes les accions) o d'una sola acció.
 * Les simulacions no hi surten; només es poden veure les d'un lot ($simulationBatch).
 */
class ActionRunsTable
{
    public static function configure(Table $table, ?ActionModel $action = null, ?int $simulationBatch = null): Table
    {
        $simulation = $simulationBatch !== null;
        // Una acció de la biblioteca s'executa en mòduls diferents: es diu en quin.
        $library = (bool) $action?->module?->isLibrary();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['action', 'version', 'student', 'triggeredBy', ...($library ? ['batch.module'] : [])])
                ->where('es_simulacio', $simulation)
                ->when($simulation, fn (Builder $q) => $q->where('execucio_id', $simulationBatch)))
            ->defaultSort('id', 'desc')
            ->poll(fn () => $simulation || RunBatch::where('origen', RunOrigin::Action)->whereNull('data_fi')->exists() ? '5s' : null)
            ->emptyStateHeading($simulation ? 'Encara no hi ha resultats' : 'Encara no s\'ha executat')
            ->emptyStateDescription($simulation ? 'La simulació és a la cua o s\'està executant.' : null)
            ->recordAction('sortida')
            ->columns([
                TextColumn::make('action.nom')
                    ->label('Acció')
                    ->searchable()
                    ->visible($action === null),
                TextColumn::make('batch.module.codi')
                    ->label('Mòdul')
                    ->visible($library),
                TextColumn::make('version.versio')
                    ->label('Versió')
                    ->prefix('v')
                    ->tooltip(fn ($record) => ($executor = $record->version?->effectiveExecutor()) ? "Executor: {$executor->value}" : null),
                TextColumn::make('student.nom_complet')
                    ->label('Alumne')
                    ->formatStateUsing(fn (ActionRun $record) => $record->student->label())
                    ->searchable(['nom_complet', 'usuari']),
                TextColumn::make('triggeredBy.nom')
                    ->label('Llançat per')
                    ->placeholder('consola'),
                TextColumn::make('estat')
                    ->badge(),
                TextColumn::make('resum')
                    ->label('ok / changed / failed')
                    ->state(fn (ActionRun $record) => $record->ok === null ? null : "{$record->ok} / {$record->changed} / {$record->failed}")
                    ->placeholder('—'),
                TextColumn::make('sortida')
                    ->label('Sortida')
                    ->formatStateUsing(fn (?string $state) => strtok((string) $state, "\n"))
                    ->limit(60)
                    ->fontFamily('mono')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('data_inici')
                    ->label('Inici')
                    ->dateTime('d/m/Y H:i:s')
                    ->sortable(),
                TextColumn::make('data_fi')
                    ->label('Fi')
                    ->dateTime('d/m/Y H:i:s')
                    ->description(fn (ActionRun $record) => $record->data_inici && $record->data_fi
                        ? $record->data_inici->diffInSeconds($record->data_fi).' s'
                        : null),
            ])
            ->filters([
                // Curs, grup i mòdul primer, com a totes les llistes (a l'historial d'una acció, només el grup).
                ScopeFilters::course('curs',
                    fn (Builder $q, int $id) => $q->whereHas('action.module', fn (Builder $m) => $m->where('curs_id', $id)),
                    children: ['grup', 'modul', 'alumne_id'])
                    ->visible($action === null),
                ScopeFilters::group('grup', 'curs', fn (Builder $q, int $id) => $q->whereHas('student', fn (Builder $s) => $s->inGroup((int) $id)),
                    children: $action === null ? ['modul', 'alumne_id'] : ['alumne_id']),
                ScopeFilters::module('modul', 'curs',
                    fn (Builder $q, int $id) => $q->whereHas('action', fn (Builder $a) => $a->where('modul_id', $id)),
                    children: ['alumne_id'], group: 'grup')
                    ->visible($action === null),
                SelectFilter::make('accio_id')
                    ->label('Acció')
                    ->relationship('action', 'nom')
                    ->searchable()
                    ->preload()
                    ->visible($action === null),
                SelectFilter::make('versio_accio_id')
                    ->label('Versió')
                    ->options(fn () => $action?->versions()->orderByDesc('versio')->pluck('versio', 'id')->map(fn ($v) => "v{$v}") ?? [])
                    ->visible($action !== null && ! $simulation),
                ScopeFilters::student('alumne_id', 'curs', 'grup', 'modul', $library ? null : $action?->modul_id),
                SelectFilter::make('estat')
                    ->options(ActionStatus::class)
                    ->multiple(),
                Filter::make('dates')
                    ->columns(2)
                    ->columnSpan(2)
                    ->schema([
                        DatePicker::make('des')->label('Des de'),
                        DatePicker::make('fins')->label('Fins a'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['des'] ?? null, fn (Builder $q, $date) => $q->whereDate('data_inici', '>=', $date))
                        ->when($data['fins'] ?? null, fn (Builder $q, $date) => $q->whereDate('data_inici', '<=', $date)))
                    ->indicateUsing(fn (array $data) => array_filter([
                        filled($data['des'] ?? null) ? 'Des de '.$data['des'] : null,
                        filled($data['fins'] ?? null) ? 'Fins a '.$data['fins'] : null,
                    ]))
                    ->visible(! $simulation),
            ])
            ->recordActions([
                Action::make('sortida')
                    ->label('Sortida')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->color('gray')
                    ->modalHeading(fn (ActionRun $record) => "{$record->action->nom} · {$record->student->nom_complet}")
                    ->modalContent(fn (ActionRun $record) => view('filament.action-run-output', ['run' => $record]))
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tancar'),
            ]);
    }
}
