<?php

namespace App\Filament\Resources\Users;

use App\Enums\MemberRole;
use App\Enums\Role;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\AcademicYear;
use App\Models\Student;
use App\Models\User;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Usuaris i rols. Només els administradors hi entren. Rols: administrador (tot, inclosos els
 * usuaris), professor (el panell, sense usuaris) i alumne (no entra al panell; els crea
 * l'importador). Amb Cloudflare Access es reconeix l'usuari pel correu i no cal contrasenya.
 * Ningú es pot treure a si mateix el rol d'administrador ni desactivar-se.
 */
class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $slug = 'usuaris';

    protected static ?string $modelLabel = 'usuari';

    protected static ?string $pluralModelLabel = 'usuaris';

    protected static ?string $recordTitleAttribute = 'email';

    protected static string|UnitEnum|null $navigationGroup = 'Administració';

    protected static ?string $navigationLabel = 'Usuaris i rols';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public const ROLES = [
        'admin' => 'Administrador',
        'professor' => 'Professor',
        'alumne' => 'Alumne',
    ];

    public static function canAccess(): bool
    {
        return Auth::user()?->isAdmin() ?? false;
    }

    private static function isSelf(?User $record): bool
    {
        return $record !== null && $record->is(Auth::user());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('nom')->required()->maxLength(255),
                TextInput::make('email')
                    ->label('Correu')
                    ->email()
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->helperText(config('heimdeye.auth.mode') === 'cloudflare' ? 'El de Google Workspace: és com es reconeix en entrar.' : null),
                Toggle::make('es_admin')
                    ->label('Admin global')
                    ->inline(false)
                    ->disabled(fn (?User $record) => self::isSelf($record))
                    ->helperText(fn (?User $record) => self::isSelf($record)
                        ? 'No et pots treure l\'admin a tu mateix.'
                        : 'Tota la instal·lació: cursos, usuaris i tot el de cada curs. El rol de professor, alumne o admin d\'un curs és a la seva fitxa (Inventari → Persones).'),
                Toggle::make('es_actiu')
                    ->label('Actiu')
                    ->default(true)
                    ->inline(false)
                    ->disabled(fn (?User $record) => self::isSelf($record))
                    ->helperText('Un usuari inactiu no pot entrar.'),
                TextInput::make('password')
                    ->label('Contrasenya')
                    ->password()
                    ->revealable()
                    ->required(fn (?User $record) => $record === null && config('heimdeye.auth.mode') !== 'cloudflare')
                    ->dehydrated(fn (?string $state) => filled($state))
                    ->visible(config('heimdeye.auth.mode') !== 'cloudflare')
                    ->helperText(fn (?User $record) => $record ? 'Deixa-ho buit per no canviar-la.' : 'Només per al login local.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('nom')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['members.academicYear']))
            ->columns([
                TextColumn::make('nom')->searchable()->sortable(),
                TextColumn::make('email')->label('Correu')->searchable()->sortable(),
                IconColumn::make('es_admin')
                    ->label('Admin global')
                    ->icon(fn (bool $state) => $state ? Heroicon::OutlinedShieldCheck : null)
                    ->color('danger')
                    ->tooltip(fn (bool $state) => $state ? 'Admin de tota la instal·lació' : null),
                TextColumn::make('rols')
                    ->label('Rols per curs')
                    ->badge()
                    ->listWithLineBreaks()
                    ->state(fn (User $record) => $record->members
                        ->sortByDesc(fn (Student $m) => $m->academicYear?->data_inici)
                        ->map(fn (Student $m) => ($m->academicYear?->nom ?? '?').' · '.$m->rol->label())
                        ->values()->all())
                    // Admin del curs en taronja (l'admin global és l'escut vermell), professor en blau.
                    ->color(fn (string $state) => match (true) {
                        str_ends_with($state, MemberRole::CourseAdmin->label()) => 'warning',
                        str_ends_with($state, MemberRole::Teacher->label()) => 'info',
                        default => 'gray',
                    })
                    ->placeholder('—'),
                IconColumn::make('es_actiu')->label('Actiu')->boolean(),
            ])
            ->filters([
                SelectFilter::make('curs')
                    ->label('Curs')
                    ->options(fn () => AcademicYear::regular()->orderByDesc('data_inici')->pluck('nom', 'id'))
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null,
                        fn (Builder $q, $id) => $q->whereHas('members', fn (Builder $m) => $m->where('curs_id', $id)))),
                SelectFilter::make('tipus')
                    ->label('Tipus')
                    ->multiple()
                    ->options(['global' => 'Admin global', ...MemberRole::options()])
                    ->default(['global', MemberRole::CourseAdmin->value, MemberRole::Teacher->value])
                    ->query(function (Builder $query, array $data) {
                        $values = $data['values'] ?? [];
                        if ($values === []) {
                            return $query;
                        }
                        $roles = array_values(array_diff($values, ['global']));

                        return $query->where(fn (Builder $q) => $q
                            ->when(in_array('global', $values, true), fn (Builder $w) => $w->orWhere('es_admin', true))
                            ->when($roles !== [], fn (Builder $w) => $w->orWhereHas('members', fn (Builder $m) => $m->whereIn('rol', $roles)))
                            // Rol antic de professor, sense fitxa encara.
                            ->when(in_array(MemberRole::Teacher->value, $roles, true), fn (Builder $w) => $w->orWhere('rol', Role::Teacher->value)));
                    }),
                TernaryFilter::make('es_actiu')->label('Actiu'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->disabled(fn (User $record) => self::isSelf($record) || $record->members->isNotEmpty())
                    ->tooltip(fn (User $record) => match (true) {
                        self::isSelf($record) => 'No et pots esborrar a tu mateix.',
                        $record->members->isNotEmpty() => 'Té fitxes en algun curs: desactiva\'l o esborra les fitxes (Inventari → Persones).',
                        default => null,
                    })
                    ->modalDescription('Les execucions i els canvis que va fer es conserven, sense autor. No es pot desfer.'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageUsers::route('/'),
        ];
    }
}
