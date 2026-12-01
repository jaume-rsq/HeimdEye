<?php

namespace App\Filament\Resources\Students\Schemas;

use App\Enums\MemberRole;
use App\Models\AcademicYear;
use App\Models\Group;
use App\Models\Student;
use App\Support\Library;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

class StudentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Dades')
                    ->columns(3)
                    ->schema([
                        Select::make('rol')
                            ->label('Rol')
                            ->options(MemberRole::options())
                            ->default(MemberRole::Student->value)
                            ->required()
                            ->selectablePlaceholder(false)
                            ->helperText('Rol en aquest curs. Els professors només surten al Seguiment si tenen entorn (variables o agent), i mai al leaderboard.'),
                        TextInput::make('usuari')->required()->maxLength(255),
                        TextInput::make('nom_complet')->label('Nom complet')->required()->maxLength(255),
                        TextInput::make('ordre')->label('Ordre')->numeric()->minValue(0)
                            ->helperText('Ordena les llistes («03 · Nom»). A les plantilles, {{ ordre }} (amb dues xifres: 03).'),
                        TextInput::make('alies')->label('Àlies')->helperText('Nom al leaderboard públic.')->maxLength(255),
                        Toggle::make('es_actiu')->label('Actiu')->default(true)->inline(false),
                        Select::make('usuari_id')
                            ->label('Usuari (accés)')
                            ->relationship('user', 'email')
                            ->searchable()
                            ->preload()
                            ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get) => $rule->where('curs_id', $get('curs_id')))
                            ->validationMessages(['unique' => 'Aquest usuari ja té fitxa en aquest curs.'])
                            ->helperText('Usuari que entra amb aquesta fitxa (un per curs). L\'importador l\'enllaça sol.'),
                        Select::make('curs_id')
                            ->label('Curs')
                            ->relationship('academicYear', 'nom', fn (Builder $query) => Library::canManagePeople(auth()->user()) ? $query : $query->where('es_biblioteca', false))
                            ->default(fn () => AcademicYear::where('es_actual', true)->value('id'))
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('groups', [])),
                        Select::make('cicle_id')->label('Cicle')->relationship('cycle', 'codi')->required(),
                        Select::make('groups')
                            ->label('Grups')
                            ->relationship('groups', 'codi', modifyQueryUsing: fn (Builder $query, Get $get) => $query->where('curs_id', $get('curs_id'))->orderBy('codi'))
                            ->getOptionLabelFromRecordUsing(fn (Group $g) => $g->label())
                            ->multiple()
                            ->preload()
                            ->placeholder('Cap')
                            ->helperText('Grups-classe del curs (Administració → Grups). Un repetidor amb mòduls de 1r i de 2n pot ser a tots dos.'),
                        Select::make('modules')->label('Mòduls propis')
                            // Només id i nom: amb moduls.* el "select distinct" falla a Postgres per la columna json.
                            ->relationship('modules', 'nom', fn (Builder $query) => $query->select('moduls.id', 'moduls.nom'))
                            ->multiple()->preload()
                            ->helperText('Alumne: hi està matriculat. Professor: l\'imparteix i el pot editar.'),
                        Select::make('readModules')->label('Mòduls aliens (lectura)')
                            ->relationship('readModules', 'nom', fn (Builder $query) => $query->select('moduls.id', 'moduls.nom'))
                            ->multiple()->preload()
                            ->rule(fn (Get $get) => fn (string $attribute, $value, \Closure $fail) => array_intersect((array) $value, (array) $get('modules'))
                                ? $fail('Un mòdul no pot ser propi i alien alhora.') : null)
                            ->helperText('Es poden veure però no editar. Per coordinar-se amb altres professors.'),
                    ]),
                Section::make('Agent')
                    ->description('L\'alumne instal·la l\'agent a la seva instància amb aquesta comanda. El token el genera i el revoca el professor amb els botons de dalt; no es mostra sol.')
                    ->visible(fn (?Student $record) => $record !== null)
                    ->schema([
                        // Mateixa caixa reutilitzable que la pàgina «El meu agent» de l'alumne: pestanyes
                        // Servei/Executable, hostname i selector d'usuari, amb la comanda muntada en viu.
                        View::make('partials.agent-command-box')
                            ->viewData(fn (?Student $record) => [
                                'ctx' => $record?->agentCommandContext(),
                                'initial' => $record?->agentInstallCommand(),
                                'emptyMessage' => 'Encara no té token. Fes servir el botó «Generar token» de dalt.',
                            ]),
                        Textarea::make('instancies_agent')
                            ->label('Instàncies registrades')
                            ->dehydrated(false)
                            ->disabled()
                            ->rows(2)
                            ->visible(fn (?Student $record) => $record !== null && $record->agentInstances()->exists())
                            ->formatStateUsing(fn (?Student $record) => $record === null ? '' : $record->agentInstances()->orderBy('hostname')->get()
                                ->map(fn ($i) => sprintf('%s · %s · %s · batec %s', $i->hostname, $i->estat, $i->ip_publica ?? '?', $i->darrer_batec?->diffForHumans() ?? 'mai'))
                                ->implode("\n")),
                    ]),
                Section::make('Variables pròpies')
                    ->description('Parelles clau-valor de la persona en aquest curs (per exemple, x). Tapen les globals i les del mòdul amb el mateix nom. Què rep i d\'on surt es veu al botó Inventari.')
                    ->schema([
                        KeyValue::make('variables')
                            // Són a la taula de variables, no a les columnes de l'alumne.
                            ->formatStateUsing(fn (?Student $record) => $record?->variables ?? [])
                            ->hiddenLabel()
                            ->keyLabel('Variable')
                            ->valueLabel('Valor')
                            ->addActionLabel('Afegir variable'),
                    ]),
            ]);
    }
}
