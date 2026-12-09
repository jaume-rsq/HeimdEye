<?php

namespace App\Filament\Resources\Students\Tables;

use App\Enums\MemberRole;
use App\Filament\Support\ScopeFilters;
use App\Models\Group;
use App\Models\Student;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class StudentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('ordre')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('groups'))
            ->columns([
                TextColumn::make('ordre')->label('Ordre')->formatStateUsing(fn ($state) => sprintf('%02d', $state))->placeholder('—')->sortable(),
                TextColumn::make('rol')->label('Rol')->badge()
                    ->formatStateUsing(fn (MemberRole $state) => $state->label())
                    ->color(fn (MemberRole $state) => match ($state) {
                        MemberRole::CourseAdmin => 'danger',
                        MemberRole::Teacher => 'warning',
                        MemberRole::Student => 'gray',
                    }),
                TextColumn::make('usuari')->searchable()->sortable(),
                TextColumn::make('nom_complet')->label('Nom')->searchable()->sortable()->grow()->wrap(),
                TextColumn::make('alies')->label('Àlies')->placeholder('—'),
                TextColumn::make('groups.codi')->label('Grups')->badge()->color('gray')->placeholder('—'),
                TextColumn::make('modules.codi')->label('Mòduls propis')->badge(),
                TextColumn::make('readModules.codi')->label('Aliens')->badge()->color('gray')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('own_variables_count')
                    ->label('Variables')
                    ->tooltip('Variables pròpies de la persona')
                    ->alignCenter()
                    ->grow(false)
                    ->counts('ownVariables')
                    ->formatStateUsing(fn (int $state) => $state ?: '—'),
                IconColumn::make('es_actiu')->label('Actiu')->boolean(),
            ])
            ->filters([
                // Sense relationship(): Filament hi fa un "select distinct moduls.*" i Postgres no
                // sap comparar la columna json "combina".
                ScopeFilters::course('curs_id', fn (Builder $q, int $id) => $q->where('curs_id', $id), children: ['grup_id', 'modul']),
                ScopeFilters::group('grup_id', 'curs_id', fn (Builder $q, int $id) => $q->inGroup($id), children: ['modul']),
                ScopeFilters::module('modul', 'curs_id', fn (Builder $q, int $id) => $q->whereHas('modules', fn (Builder $m) => $m->whereKey($id)), group: 'grup_id'),
                SelectFilter::make('rol')->label('Rol')->options(MemberRole::options()),
                TernaryFilter::make('es_actiu')->label('Actiu')->default(true),
            ])
            ->recordActions([
                EditAction::make()->label('Fitxa'),
            ])
            ->toolbarActions([
                BulkAction::make('desactivar')
                    ->label('Marcar inactius')
                    ->icon(Heroicon::OutlinedPauseCircle)
                    ->requiresConfirmation()
                    ->modalDescription('Deixen de sortir a les execucions, al Seguiment i al leaderboard. No s\'esborra res.')
                    ->action(fn (Collection $records) => Student::whereKey($records->modelKeys())->update(['es_actiu' => false]))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('grup')
                    ->label('Grups')
                    ->icon(Heroicon::OutlinedUserGroup)
                    ->modalHeading('Afegir o treure d\'un grup')
                    ->schema([
                        Select::make('grup_id')
                            ->label('Grup')
                            ->options(fn () => Group::with('academicYear')->orderBy('codi')->get()->mapWithKeys(fn (Group $g) => [$g->id => "{$g->label()} ({$g->academicYear->nom})"]))
                            ->required(),
                        Radio::make('accio')
                            ->hiddenLabel()
                            ->options(['afegir' => 'Afegir al grup', 'treure' => 'Treure del grup'])
                            ->default('afegir')
                            ->inline()
                            ->required(),
                    ])
                    ->action(function (Collection $records, array $data) {
                        $records->each(fn (Student $s) => $data['accio'] === 'treure'
                            ? $s->groups()->detach($data['grup_id'])
                            : $s->groups()->syncWithoutDetaching([$data['grup_id']]));
                        Notification::make()->success()->title($records->count().' '.($records->count() === 1 ? 'persona canviada' : 'persones canviades').' de grup')->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                // Token de l'agent per a tots els marcats; per defecte, només als que no en tenen.
                BulkAction::make('token')
                    ->label('Generar token')
                    ->icon(Heroicon::OutlinedKey)
                    ->modalHeading('Generar token de l\'agent')
                    ->modalDescription('Es genera un token per a les persones marcades que encara no en tenen. La comanda d\'instal·lació surt a la fitxa de cadascuna.')
                    ->modalSubmitActionLabel('Generar')
                    ->schema([
                        Checkbox::make('regenerar')
                            ->label('Regenerar també els que ja en tenen')
                            ->helperText('L\'agent d\'aquests alumnes deixarà de connectar fins que el reinstal·lin amb la comanda nova.'),
                    ])
                    ->action(function (Collection $records, array $data) {
                        $students = $records->filter(fn (Student $s) => ($data['regenerar'] ?? false) || blank($s->token_agent));
                        $students->each(fn (Student $s) => $s->regenerateAgentToken());
                        $skipped = $records->count() - $students->count();
                        Notification::make()->success()
                            ->title($students->count().' '.($students->count() === 1 ? 'token generat' : 'tokens generats'))
                            ->body($skipped ? "{$skipped} ja en tenien i no s'han tocat." : null)
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('activar')
                    ->label('Marcar actius')
                    ->icon(Heroicon::OutlinedPlayCircle)
                    ->action(fn (Collection $records) => Student::whereKey($records->modelKeys())->update(['es_actiu' => true]))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('esborrar')
                    ->label('Esborrar')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->authorize(fn () => auth()->user()?->can('deleteAny', Student::class))
                    ->modalHeading(fn (Collection $records) => 'Esborrar '.$records->count().' '.($records->count() === 1 ? 'persona' : 'persones'))
                    ->modalDescription('S\'esborraran també totes les seves execucions de checks i accions i els seus assoliments. Si només han deixat el curs, millor marca\'ls com a inactius. No es pot desfer.')
                    ->modalSubmitActionLabel('Esborrar')
                    ->schema(fn (Collection $records) => [
                        Text::make(new HtmlString('<ul style="max-height: 14rem; overflow-y: auto; margin: 0; padding-left: 1.2rem; list-style: disc">'
                            .$records->sortBy('ordre')->map(fn (Student $s) => '<li>'.e($s->orderLabel().' · '.$s->usuari.' · '.$s->nom_complet).'</li>')->implode('')
                            .'</ul>')),
                        TextInput::make('confirmacio')
                            ->label('Escriu «esborrar» per confirmar')
                            ->required()
                            ->in(['esborrar'])
                            ->validationMessages(['in' => 'Escriu exactament «esborrar».'])
                            ->autocomplete(false),
                    ])
                    ->action(function (Collection $records) {
                        $records->each->delete();
                        Notification::make()->success()->title($records->count().' '.($records->count() === 1 ? 'persona esborrada' : 'persones esborrades'))->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }
}
