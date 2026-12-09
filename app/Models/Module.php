<?php

namespace App\Models;

use App\Enums\MemberRole;
use App\Enums\ModuleAccess;
use App\Enums\ModuleKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Collection;

class Module extends Model
{
    protected $table = 'moduls';

    protected $fillable = [
        'curs_id', 'cicle_id', 'codi', 'nom', 'descripcio', 'tipus',
        'combina', 'secret_acces_id',
    ];

    protected function casts(): array
    {
        return [
            'tipus' => ModuleKind::class,
            'combina' => 'array',
        ];
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'curs_id');
    }

    /**
     * És el mòdul de la biblioteca de checks i accions (sense alumnes, no compta per a res). Els mòduls
     * d'aula també són al curs Biblioteca, però no ho són: hi ha equips que fan d'alumnes.
     */
    public function isLibrary(): bool
    {
        return (bool) $this->academicYear?->es_biblioteca && ! $this->isClassroom();
    }

    /** Mòdul d'aula: els seus «alumnes» són els equips d'una aula. */
    public function isClassroom(): bool
    {
        return $this->tipus === ModuleKind::Classroom;
    }

    /** Mòduls de veritat: tots menys el de la biblioteca (els d'aula sí que hi són). */
    public function scopeRegular(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereHas('academicYear', fn (Builder $y) => $y->where('es_biblioteca', false))
            ->orWhere('moduls.tipus', ModuleKind::Classroom->value));
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(Cycle::class, 'cicle_id');
    }

    /** Accés per defecte als equips (un secret d'usuari i contrasenya o de clau SSH). */
    public function access(): BelongsTo
    {
        return $this->belongsTo(Secret::class, 'secret_acces_id');
    }

    /**
     * Totes les persones del curs relacionades amb el mòdul, amb l'accés al pivot (propi o lectura).
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'modul_alumne', 'modul_id', 'alumne_id')->withPivot('acces');
    }

    /**
     * Les persones que s'avaluen al mòdul: els alumnes matriculats i els professors que l'imparteixen
     * i tenen entorn de proves (variables pròpies o agent). Són les que surten al Seguiment i sobre
     * les quals s'executen els checks. Al Leaderboard només hi van els alumnes (Student::scopeStudents).
     */
    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'modul_alumne', 'modul_id', 'alumne_id')
            ->wherePivot('acces', ModuleAccess::Own->value)
            ->where(fn (Builder $q) => $q->where('alumnes.rol', MemberRole::Student->value)
                ->orWhereNotNull('alumnes.token_agent')
                ->orWhereExists(fn ($v) => $v->selectRaw('1')->from('variables')->whereColumn('variables.alumne_id', 'alumnes.id')));
    }

    /** Professors (i admins del curs) que imparteixen el mòdul. */
    public function teachers(): Builder
    {
        return User::query()->whereIn('usuaris.id', Student::query()
            ->select('alumnes.usuari_id')
            ->whereIn('alumnes.rol', [MemberRole::Teacher->value, MemberRole::CourseAdmin->value])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('modul_alumne')
                ->whereColumn('modul_alumne.alumne_id', 'alumnes.id')
                ->where('modul_alumne.modul_id', $this->id)
                ->where('modul_alumne.acces', ModuleAccess::Own->value)));
    }

    /**
     * Fa professor del mòdul l'usuari: li crea (o reaprofita) la fitxa del curs i hi afegeix el mòdul
     * com a propi. Una fitxa d'alumne del mateix curs no es toca.
     */
    public function addTeacher(User $user, MemberRole $role = MemberRole::Teacher): Student
    {
        $member = Student::firstOrNew(['usuari_id' => $user->id, 'curs_id' => $this->curs_id]);
        if (! $member->exists) {
            $member->fill([
                'cicle_id' => $this->cicle_id,
                'rol' => $role,
                'usuari' => Student::freeUsername($this->curs_id, strtolower((string) strstr($user->email, '@', true)) ?: 'professor'),
                'nom_complet' => $user->nom,
                'es_actiu' => true,
            ])->save();
        } elseif ($member->rol === MemberRole::Student) {
            return $member;
        }
        $member->modules()->syncWithoutDetaching([$this->id]);

        return $member;
    }

    /** Mòduls amb algun alumne del grup matriculat (sense grup, tots). */
    public function scopeWithGroup(Builder $query, ?int $groupId): Builder
    {
        return $query->when($groupId, fn (Builder $q) => $q->whereHas('students', fn (Builder $s) => $s->inGroup($groupId)));
    }

    /** «9991 SX+SI+AW». */
    public function label(): string
    {
        return trim("{$this->codi} {$this->nom}");
    }

    public function blocks(): HasMany
    {
        return $this->hasMany(Block::class, 'modul_id')->orderBy('posicio');
    }

    /** Tipus d'equip propis del mòdul (els que veu, amb els globals i els del curs, a visibleHostTypes). */
    public function hostTypes(): HasMany
    {
        return $this->hasMany(HostType::class, 'modul_id')->orderBy('posicio')->orderBy('id');
    }

    /**
     * Tipus d'equip que veu el mòdul: un de mòdul tapa un de curs o global amb el mateix nom.
     *
     * @return Collection<int, HostType>
     */
    public function visibleHostTypes(): Collection
    {
        return HostType::query()->visibleFrom($this)->with(['access', 'ownVariables'])->get()
            ->sortBy(fn (HostType $type) => $type->nivell->rank())
            ->keyBy('nom')
            ->sortBy([['posicio', 'asc'], ['id', 'asc']])
            ->each(fn (HostType $type) => $type->modul_id === $this->id && $type->setRelation('module', $this))
            ->values();
    }

    /** Variables pròpies del mòdul (les globals i les del curs es veuen amb Variable::visibleFrom). */
    public function variables(): HasMany
    {
        return $this->hasMany(Variable::class, 'modul_id');
    }

    /** Secrets propis del mòdul (els que veu, amb els globals i els del curs, a visibleSecrets). */
    public function secrets(): HasMany
    {
        return $this->hasMany(Secret::class, 'modul_id');
    }

    /**
     * Secrets que veu el mòdul, per clau: un de mòdul tapa un de curs, que tapa un de global.
     *
     * @return Collection<string, Secret>
     */
    public function visibleSecrets(): Collection
    {
        return Secret::query()->visibleFrom($this)->get()
            ->sortBy(fn (Secret $secret) => $secret->nivell->rank())
            ->keyBy('clau');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(Action::class, 'modul_id')->orderBy('posicio');
    }

    public function tasks(): HasManyThrough
    {
        return $this->hasManyThrough(Task::class, Block::class, 'modul_id', 'bloc_id');
    }
}
