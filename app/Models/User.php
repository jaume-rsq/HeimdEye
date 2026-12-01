<?php

namespace App\Models;

use App\Enums\MemberRole;
use App\Enums\ModuleAccess;
use App\Enums\Role;
use App\Support\Demo;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable implements FilamentUser, HasName
{
    protected $table = 'usuaris';

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'nom',
        'email',
        'password',
        'rol',
        'es_admin',
        'es_actiu',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'rol' => Role::class,
            'es_admin' => 'boolean',
            'es_actiu' => 'boolean',
        ];
    }

    /** Fitxes de la persona, una per curs, amb el rol i els mòduls d'aquell curs. */
    public function members(): HasMany
    {
        return $this->hasMany(Student::class, 'usuari_id');
    }

    /** Fitxa d'alumne més recent (la del curs actual si n'hi ha). */
    public function student(): HasOne
    {
        return $this->hasOne(Student::class, 'usuari_id')
            ->where('alumnes.rol', MemberRole::Student->value)
            ->orderByDesc(AcademicYear::select('es_actual')->whereColumn('cursos.id', 'alumnes.curs_id'))
            ->orderByDesc('alumnes.curs_id');
    }

    /**
     * Mòduls que pot gestionar: els propis de les seves fitxes de professor, i tots els dels cursos on
     * és admin del curs. Un admin global els gestiona tots, però això ho decideix qui pregunta (isAdmin).
     *
     * @return Builder<Module>
     */
    public function modules(): Builder
    {
        $teacher = Student::query()->where('usuari_id', $this->id)->where('es_actiu', true);

        return Module::query()->where(fn (Builder $q) => $q
            ->whereIn('moduls.id', DB::table('modul_alumne')->select('modul_id')
                ->where('acces', ModuleAccess::Own->value)
                ->whereIn('alumne_id', (clone $teacher)->where('rol', MemberRole::Teacher->value)->select('id')))
            ->orWhereIn('moduls.curs_id', (clone $teacher)->where('rol', MemberRole::CourseAdmin->value)->select('curs_id')));
    }

    /** Mòduls que només pot veure (aliens), sense comptar els que ja gestiona. */
    public function readModules(): Builder
    {
        return Module::query()
            ->whereIn('moduls.id', DB::table('modul_alumne')->select('modul_id')
                ->where('acces', ModuleAccess::Read->value)
                ->whereIn('alumne_id', Student::query()->where('usuari_id', $this->id)->where('es_actiu', true)
                    ->whereIn('rol', [MemberRole::Teacher->value, MemberRole::CourseAdmin->value])->select('id')))
            ->whereNotIn('moduls.id', $this->modules()->select('moduls.id'));
    }

    /** Mòduls que pot veure: els que gestiona i els aliens. */
    public function visibleModules(): Builder
    {
        return Module::query()->where(fn (Builder $q) => $q
            ->whereIn('moduls.id', $this->modules()->select('moduls.id'))
            ->orWhereIn('moduls.id', $this->readModules()->select('moduls.id')));
    }

    /** El fa professor dels mòduls (crea la fitxa del curs si no en té). */
    public function teach(Module|int|iterable ...$modules): void
    {
        foreach ($modules as $item) {
            foreach (is_iterable($item) ? $item : [$item] as $module) {
                ($module instanceof Module ? $module : Module::findOrFail($module))->addTeacher($this);
            }
        }
    }

    public function isAdmin(): bool
    {
        return (bool) $this->es_admin;
    }

    /**
     * Admin global, o professor / admin del curs en alguna fitxa activa. Mentre no es faci la neteja,
     * els usuaris amb el rol antic de professor també entren al panell (però sense mòduls si no tenen fitxa).
     */
    public function isTeacher(): bool
    {
        return $this->isAdmin() || $this->rol === Role::Teacher || $this->members()->where('es_actiu', true)
            ->whereIn('rol', [MemberRole::Teacher->value, MemberRole::CourseAdmin->value])->exists();
    }

    /** Té alguna fitxa d'alumne activa. */
    public function isStudent(): bool
    {
        return $this->members()->where('es_actiu', true)->where('rol', MemberRole::Student->value)->exists();
    }

    /**
     * Pot editar un check: un administrador, o un professor del mòdul del check (a la demo, només si
     * l'ha creat ell). La biblioteca de checks i accions és de tots els professors.
     */
    public function canEditCheck(Check $check): bool
    {
        return $this->es_actiu && ($this->isAdmin()
            || ($this->isTeacher()
                && ($check->module?->isLibrary() || $this->modules()->whereKey($check->task?->block?->modul_id)->exists())
                && Demo::ownsCheck($this, $check)));
    }

    /** Al panell admin hi entren els administradors i els professors actius; al d'alumne, els alumnes actius amb fitxa. */
    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->es_actiu) {
            return false;
        }

        return $panel->getId() === 'alumne'
            ? $this->isStudent()
            : $this->isTeacher();
    }

    /** Panell on ha d'anar l'usuari quan entra. */
    public function homePath(): string
    {
        return $this->isTeacher() ? '/admin' : '/alumne';
    }

    protected static function booted(): void
    {
        // Compatibilitat: qui es crea amb el rol antic d'admin és admin global.
        static::creating(function (User $user) {
            if ($user->rol === Role::Admin) {
                $user->es_admin = true;
            }
        });
    }

    public function getFilamentName(): string
    {
        return $this->nom;
    }
}
