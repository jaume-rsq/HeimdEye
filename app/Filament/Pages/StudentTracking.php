<?php

namespace App\Filament\Pages;

use App\Filament\Actions\ExtendChecks;
use App\Filament\Pages\Concerns\RemembersScope;
use App\Models\AcademicYear;
use App\Models\Block;
use App\Models\Check;
use App\Models\CheckStudent;
use App\Models\Group;
use App\Models\Module;
use App\Models\RunBatch;
use App\Models\Student;
use App\Models\Task;
use App\Models\User;
use App\Runner\CheckRunner;
use App\Support\CodePreview;
use App\Support\Leaderboard;
use App\Support\StudentProgress;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * Seguiment d'un alumne: una targeta per mòdul i, del mòdul triat, cada check agrupat per bloc i
 * tasca amb l'estat, la darrera execució i els canvis d'estat. Des d'aquí es verifica ara i es
 * corregeix l'estat a mà. Un professor només hi veu els mòduls que imparteix; un administrador, tots.
 */
class StudentTracking extends Page
{
    use RemembersScope;

    /** El seguiment també recorda l'alumne; un alumne o una tasca a la URL manen. */
    protected function rememberedScope(): array
    {
        return ['curs', 'grup', 'modul', 'alumne'];
    }

    protected function scopeLinkProperties(): array
    {
        return ['curs', 'grup', 'modul', 'alumne', 'tasca'];
    }

    /** La vista de l'alumne (El meu seguiment) sempre és la seva: no recorda res. */
    protected function remembersScope(): bool
    {
        return ! $this->readonly();
    }

    protected static ?string $slug = 'seguiment';

    protected static ?string $title = 'Seguiment';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    protected static ?int $navigationSort = -9;

    protected string $view = 'filament.pages.student-tracking';

    protected Width|string|null $maxContentWidth = Width::Full;

    #[Url]
    public ?int $curs = null;

    #[Url]
    public ?int $grup = null;

    #[Url]
    public ?int $alumne = null;

    #[Url]
    public ?int $modul = null;

    #[Url]
    public ?int $bloc = null;

    #[Url]
    public ?int $tasca = null;

    #[Url]
    public ?string $estat = null;

    #[Url]
    public bool $obligatoris = false;

    /** Ordre de la taula: null = posició (agrupada per bloc i tasca); primer o punts (amb - davant, descendent) = llista plana. */
    #[Url]
    public ?string $ordre = null;

    private const SORTS = ['primer', '-primer', 'punts', '-punts'];

    /** Lots llançats amb Verificar que encara no han acabat: mentre n'hi ha, la pàgina es posa al dia sola. */
    public array $pending = [];

    public function mount(): void
    {
        $this->restoreScope();
        // Un alumne a la URL (des del leaderboard, la fitxa...) porta el seu grup i un dels seus mòduls.
        $linked = $this->alumne ? Student::find($this->alumne) : null;
        if ($linked && $this->years()->contains('id', $linked->curs_id)) {
            $this->curs = $linked->curs_id;
        }
        $this->ensureYear();
        if ($linked && ($group = $linked->groups->first(fn ($g) => $this->groups()->contains('id', $g->id)))) {
            $this->grup = $group->id;
        }
        $this->ensureGroup();
        $modules = $this->modules();
        if ($this->modul !== null && ! $modules->contains('id', $this->modul)) {
            $this->modul = null;
        }
        // Una tasca a la URL porta el seu mòdul.
        if ($this->tasca && ($task = Task::with('block')->find($this->tasca)) && $modules->contains('id', $task->block->modul_id)) {
            $this->modul ??= $task->block->modul_id;
        }
        if ($linked && $this->modul === null) {
            $enrolled = $linked->modules()->pluck('moduls.id');
            $this->modul = $modules->first(fn (Module $m) => $enrolled->contains($m->id))?->id;
        }
        $this->ensureModule();
    }

    public function updatedCurs(): void
    {
        $this->ensureYear();
        unset($this->groups, $this->modules);
        $this->ensureGroup();
        unset($this->modules);
        $this->ensureModule();
    }

    /** El curs triat, si l'usuari hi té mòduls; si no, l'actual (o el més nou). A la vista de l'alumne, cap. */
    private function ensureYear(): void
    {
        $years = $this->years();
        if ($this->curs === null || ! $years->contains('id', $this->curs)) {
            $current = AcademicYear::where('es_actual', true)->value('id');
            $this->curs = $years->contains('id', $current) ? $current : $years->first()?->id;
        }
    }

    /** @return Collection<int, AcademicYear> cursos dels mòduls visibles, el més nou primer */
    #[Computed]
    public function years(): Collection
    {
        if ($this->readonly()) {
            return collect();
        }

        return AcademicYear::whereKey($this->visibleModules()->pluck('curs_id')->unique()->values()->all())
            ->orderByDesc('data_inici')->get();
    }

    public function updatedGrup(): void
    {
        $this->ensureGroup();
        unset($this->modules);
        $this->ensureModule();
    }

    public function updatedAlumne(): void
    {
        $this->ensureModule();
    }

    public function updatedModul(): void
    {
        $this->bloc = null;
        $this->tasca = null;
        $this->ensureModule();
    }

    public function updatedBloc(): void
    {
        $this->tasca = null;
    }

    /**
     * Sempre hi ha un grup triat (no hi ha «Tots els grups»): el de la URL si és vàlid; si no, el
     * primer. Només sense cap grup (o a la vista de l'alumne) es queda buit i es veuen tots.
     */
    private function ensureGroup(): void
    {
        $groups = $this->readonly() ? collect() : $this->groups();
        if ($this->grup === null || ! $groups->contains('id', $this->grup)) {
            $this->grup = $groups->first()?->id;
        }
    }

    /**
     * El mòdul ha de ser un dels visibles (del grup triat) i l'alumne, un dels seus matriculats; si
     * no, el primer de cada llista.
     */
    private function ensureModule(): void
    {
        $ids = $this->modules()->pluck('id');
        if ($this->modul === null || ! $ids->contains($this->modul)) {
            $this->modul = $ids->first();
        }
        unset($this->students, $this->student, $this->studentModules, $this->module, $this->cards, $this->progress, $this->table, $this->blocks);
        $students = $this->students();
        if ($this->alumne === null || ! $students->contains('id', $this->alumne)) {
            $this->alumne = $students->first()?->id;
            unset($this->student, $this->studentModules, $this->module, $this->cards, $this->progress, $this->table);
        }
        // El bloc i la tasca de la URL es mantenen si són del mòdul (en tornar enrere, la URL no
        // porta el mòdul quan és el primer i s'ha de triar de nou).
        if ($this->bloc !== null && ! Block::whereKey($this->bloc)->where('modul_id', $this->modul)->exists()) {
            $this->bloc = null;
        }
        if ($this->tasca !== null && ! Task::whereKey($this->tasca)->whereHas('block', fn ($q) => $q->where('modul_id', $this->modul))->exists()) {
            $this->tasca = null;
        }
    }

    /**
     * Mòduls que pot veure l'usuari: tots per a un administrador, els que imparteix per a un professor.
     * Amb un grup, només els que hi tenen algun alumne matriculat. Primer els del curs actual.
     *
     * @return Collection<int, Module>
     */
    #[Computed]
    public function modules(): Collection
    {
        return $this->visibleModules()
            ->when($this->curs, fn (Collection $c) => $c->where('curs_id', $this->curs))
            ->when($this->grup, fn (Collection $c) => $c->whereIn('id', Module::whereKey($c->modelKeys())->withGroup($this->grup)->pluck('id')))
            ->values();
    }

    /** @return Collection<int, Module> tots els mòduls que pot veure l'usuari, sense filtrar per grup */
    #[Computed]
    public function visibleModules(): Collection
    {
        /** @var User $user */
        $user = Auth::user();
        $current = AcademicYear::where('es_actual', true)->value('id');
        $query = ($user->isAdmin() ? Module::query() : $user->visibleModules())->regular();

        return $query->with('academicYear')->get()
            ->sortBy(fn (Module $m) => [$m->curs_id === $current ? 0 : 1, $m->codi, $m->nom])
            ->values();
    }

    /** @return Collection<int, Group> grups amb algun alumne en els mòduls visibles, primer els del curs actual */
    #[Computed]
    public function groups(): Collection
    {
        $current = AcademicYear::where('es_actual', true)->value('id');

        return Group::withStudentsIn($this->visibleModules()->modelKeys())
            ->when($this->curs, fn ($q) => $q->where('curs_id', $this->curs))->get()
            ->sortBy(fn (Group $g) => [$g->curs_id === $current ? 0 : 1, $g->codi])
            ->values();
    }

    /** @return Collection<int, Student> alumnes matriculats al mòdul triat (i del grup, si n'hi ha) */
    #[Computed]
    public function students(): Collection
    {
        if (! $this->modul) {
            return collect();
        }

        // Els avaluats del mòdul: alumnes, i professors amb entorn (variables o agent).
        return Module::find($this->modul)?->students()
            ->when($this->grup, fn ($q) => $q->inGroup($this->grup))
            ->orderByDesc('es_actiu')->orderBy('ordre')->orderBy('nom_complet')
            ->get() ?? collect();
    }

    #[Computed]
    public function student(): ?Student
    {
        return $this->alumne ? $this->students()->firstWhere('id', $this->alumne) : null;
    }

    /** @return Collection<int, Module> mòduls de la llista en què està matriculat l'alumne */
    #[Computed]
    public function studentModules(): Collection
    {
        $student = $this->student();
        if ($student === null) {
            return collect();
        }
        $enrolled = $student->modules()->pluck('moduls.id');

        return $this->modules()->filter(fn (Module $m) => $enrolled->contains($m->id))->values();
    }

    public function getHeader(): ?View
    {
        return view('filament.partials.group-module-header', [
            'title' => static::$title,
            'years' => $this->years(),
            'groups' => $this->readonly() ? collect() : $this->groups(),
            'modules' => $this->modules(),
        ]);
    }

    /** Resum del mòdul triat per a l'alumne, tret del leaderboard (posició, punts, obligatoris, blocs). */
    #[Computed]
    public function cards(): array
    {
        return $this->studentModules()->where('id', $this->modul)->map(function (Module $module) {
            // La posició, respecte al grup-classe triat (a la vista de l'alumne, el seu).
            $group = $this->readonly()
                ? $this->student()?->groups()->whereHas('students.modules', fn ($q) => $q->whereKey($module->id))->value('grups.id')
                : $this->grup;
            $board = app(Leaderboard::class)->build($module, groupId: $group);
            $row = collect($board['rows'])->firstWhere('student.id', $this->alumne);
            $last = $this->student()->runs()
                ->whereIn('check_id', Check::whereIn('tasca_id', $module->tasks()->select('tasques.id'))->withoutIncidents()->select('id'))
                ->max('data_execucio');

            return ['module' => $module, 'board' => $board, 'row' => $row, 'alumnes' => count($board['rows']), 'darrera_execucio' => $last];
        })->all();
    }

    #[Computed]
    public function module(): ?Module
    {
        return $this->modul ? $this->studentModules()->firstWhere('id', $this->modul) : null;
    }

    #[Computed]
    public function progress(): array
    {
        if (! $this->student() || ! $this->module()) {
            return [];
        }

        return app(StudentProgress::class)->build($this->student(), $this->module(), [
            'bloc' => $this->bloc, 'tasca' => $this->tasca, 'estat' => $this->estat, 'obligatoris' => $this->obligatoris,
        ], studentView: $this->readonly());
    }

    /** Ordena per una columna; un segon clic en canvia el sentit. Posició torna a l'ordre agrupat. */
    public function sortBy(?string $column): void
    {
        $first = ['primer' => 'primer', 'punts' => '-punts'];
        $this->ordre = match (true) {
            ! isset($first[$column]) => null,
            ltrim((string) $this->ordre, '-') === $column => str_starts_with($this->ordre, '-') ? $column : '-'.$column,
            default => $first[$column],
        };
    }

    /**
     * La taula tal com es mostra: per posició, els blocs i les tasques de progress(); per una altra
     * columna, un sol grup sense capçaleres (flat) amb tots els checks ordenats.
     *
     * @return array{flat: bool, groups: array}
     */
    #[Computed]
    public function table(): array
    {
        if (! in_array($this->ordre, self::SORTS, true) || $this->progress === []) {
            return ['flat' => false, 'groups' => $this->progress];
        }

        $desc = str_starts_with($this->ordre, '-');
        $rows = collect($this->progress)->flatMap(fn (array $g) => collect($g['tasks'])->flatMap(fn (array $t) => $t['rows']))->values();
        // Els que no tenen valor (mai assolits) sempre al final; a igualtat, l'ordre de posició.
        $key = ltrim($this->ordre, '-') === 'primer'
            ? fn (array $r) => $r['state']?->data_primer_assoliment?->getTimestamp()
            : fn (array $r) => (float) $r['punts'];
        $rows = $rows->map(fn (array $r, int $i) => [$r, $key($r), $i])
            ->sort(function (array $a, array $b) use ($desc) {
                if (($a[1] === null) !== ($b[1] === null)) {
                    return $a[1] === null ? 1 : -1;
                }
                $cmp = $desc ? $b[1] <=> $a[1] : $a[1] <=> $b[1];

                return $cmp ?: $a[2] <=> $b[2];
            })
            ->map(fn (array $x) => $x[0])->values()->all();

        $first = $this->progress[0];

        return ['flat' => true, 'groups' => [['block' => $first['block'], 'resum' => $first['resum'], 'tasks' => [['task' => null, 'rows' => $rows]]]]];
    }

    /** @return Collection<int, Block> */
    #[Computed]
    public function blocks(): Collection
    {
        return $this->module()?->blocks()->with('tasks')->reorder()->orderBy('posicio')->orderBy('numero')->get() ?? collect();
    }

    /** Alumne anterior i següent de la llista, per anar-hi sense perdre el filtre. */
    public function neighbour(int $step): ?int
    {
        $ids = $this->students()->pluck('id')->values();
        $i = $ids->search($this->alumne);

        return $i === false ? null : $ids->get($i + $step);
    }

    public function go(int $step): void
    {
        if ($id = $this->neighbour($step)) {
            $this->alumne = $id;
            $this->ensureModule();
        }
    }

    /** La vista de l'alumne (El meu seguiment) no deixa verificar, corregir ni canviar d'alumne. */
    public function readonly(): bool
    {
        return false;
    }

    /** Si l'usuari pot editar el check (administrador o professor del mòdul). */
    public function canEdit(Check $check): bool
    {
        /** @var User $user */
        $user = Auth::user();

        return $user->isAdmin() || $this->editableModules()->contains($check->task?->block?->modul_id);
    }

    /** Si l'usuari pot canviar els checks d'aquest mòdul (prorrogar-ne un bloc). */
    public function canEditModule(): bool
    {
        /** @var User $user */
        $user = Auth::user();
        $module = $this->module();

        return $module !== null && ! $this->readonly() && ($user->isAdmin() || $this->editableModules()->contains($module->id));
    }

    /** @return Collection<int, int> mòduls que imparteix l'usuari */
    #[Computed]
    public function editableModules(): Collection
    {
        /** @var User $user */
        $user = Auth::user();

        return $user->modules()->pluck('moduls.id');
    }

    /** Verifica ara un check, els d'una tasca o els de tot el mòdul, per a aquest alumne. */
    public function verify(?int $checkId = null, ?int $taskId = null, ?int $blockId = null): void
    {
        $module = $this->module();
        $student = $this->student();
        if (! $module || ! $student) {
            return;
        }
        $checks = Check::query()
            ->whereIn('tasca_id', $module->tasks()->select('tasques.id'))
            ->when($checkId, fn ($q) => $q->whereKey($checkId))
            ->when($taskId, fn ($q) => $q->where('tasca_id', $taskId))
            ->when($blockId, fn ($q) => $q->whereIn('tasca_id', Task::where('bloc_id', $blockId)->select('id')))
            // Una tasca, un bloc o el mòdul sencer: sense els d'incidència, que es llancen d'un en un.
            ->when(! $checkId, fn ($q) => $q->withoutIncidents())
            ->with('currentVersion')
            ->get();

        if ($checks->isEmpty() && ! $checkId) {
            Notification::make()->warning()->title('No hi ha cap check per verificar')
                ->body('Els checks d\'incidència es verifiquen d\'un en un.')->send();

            return;
        }

        $queued = 0;
        $errors = [];
        foreach ($checks as $check) {
            try {
                $this->pending[] = app(CheckRunner::class)->launch($check, collect([$student]), Auth::user())->id;
                $queued++;
            } catch (InvalidArgumentException $e) {
                $errors[] = $this->verifyError($check, $e);
            }
        }

        Notification::make()
            ->{$errors ? 'warning' : 'success'}()
            ->title($queued === 1 ? 'Check a la cua' : "{$queued} checks a la cua")
            ->body($errors ? implode("\n", $errors) : 'La pàgina es posa al dia sola a mesura que acaben.')
            ->send();
        unset($this->table, $this->progress, $this->cards);
    }

    /** El text de l'avís quan un check no es pot llançar. */
    protected function verifyError(Check $check, InvalidArgumentException $e): string
    {
        return "{$check->nom}: {$e->getMessage()}";
    }

    /** Minuts que l'alumne ha d'esperar entre dues verificacions d'aquest check (per als textos). */
    public function verifyEveryMinutes(Check $check): int
    {
        return 0;
    }

    /** Cada pocs segons mentre hi ha verificacions en marxa: torna a llegir els resultats. */
    public function refreshPending(): void
    {
        // Un lot que fa més d'una hora que corre ja no s'espera (worker aturat, per exemple).
        $this->pending = RunBatch::whereKey($this->pending)
            ->whereNull('data_fi')
            ->where('data_inici', '>', now()->subHour())
            ->pluck('id')->all();
        unset($this->table, $this->progress, $this->cards);
    }

    /**
     * Informació pedagògica del check, com la veurà l'alumne: el text del professor (objectiu i
     * justificació) i el codi amb les dades reals de l'alumne.
     */
    public function infoAction(): Action
    {
        return Action::make('info')
            ->label('Info')
            ->modalHeading(fn (array $arguments) => $this->visibleCheck($arguments)?->nom)
            ->modalWidth(Width::FourExtraLarge)
            ->modalContent(function (array $arguments) {
                $check = $this->visibleCheck($arguments);

                return view('filament.check-info', [
                    'check' => $check,
                    'preview' => $check && $this->student() ? app(CodePreview::class)->for($check, $this->student()) : null,
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tancar');
    }

    /** Si aquí es pot verificar ara aquest check per a l'alumne: els professors, sempre. */
    public function canVerify(Check $check): bool
    {
        return ! $this->readonly();
    }

    /** Minuts que falten per poder tornar a verificar aquest check (0: ja es pot). */
    public function verifyWaitMinutes(Check $check): int
    {
        return 0;
    }

    /** Un check del mòdul triat (els arguments venen del navegador). */
    protected function visibleCheck(array $arguments): ?Check
    {
        $module = $this->module();

        return $module ? Check::whereIn('tasca_id', $module->tasks()->select('tasques.id'))
            ->with(['currentVersion', 'task.block.module'])
            ->find($arguments['check'] ?? 0) : null;
    }

    /** Correcció del professor: Automàtic (sense correcció), Assolit o No assolit, amb un comentari. */
    public function correctAction(): Action
    {
        return Action::make('correct')
            ->label('Corregir')
            ->modalHeading(fn (array $arguments) => 'Corregir «'.Check::find($arguments['check'] ?? 0)?->nom.'»')
            ->modalDescription('L\'estat del professor mana sobre el resultat automàtic, també al leaderboard. El comentari el veurà l\'alumne.')
            ->fillForm(function (array $arguments) {
                $state = CheckStudent::where('check_id', $arguments['check'] ?? 0)->where('alumne_id', $this->alumne)->first();

                return [
                    'estat' => match ($state?->estat_professor) {
                        true => 'assolit',
                        false => 'no_assolit',
                        null => 'auto',
                    },
                    'comentari' => $state?->comentari_professor,
                ];
            })
            ->schema([
                Radio::make('estat')
                    ->options(['auto' => 'Automàtic (el resultat de les execucions)', 'assolit' => 'Assolit', 'no_assolit' => 'No assolit'])
                    ->required(),
                Textarea::make('comentari')->label('Comentari per a l\'alumne')->rows(3),
            ])
            ->action(function (array $data, array $arguments) {
                $check = Check::whereIn('tasca_id', $this->module()?->tasks()->select('tasques.id'))->findOrFail($arguments['check'] ?? 0);
                $state = CheckStudent::firstOrNew(['check_id' => $check->id, 'alumne_id' => $this->alumne]);
                $state->estat_professor = match ($data['estat']) {
                    'assolit' => true,
                    'no_assolit' => false,
                    default => null,
                };
                $state->comentari_professor = filled($data['comentari']) ? $data['comentari'] : null;
                // Les correccions d'abans de data_correccio la prenen en tornar-les a desar.
                if ($state->isDirty(['estat_professor', 'comentari_professor']) || ($state->estat_professor !== null && $state->data_correccio === null)) {
                    $state->modificat_per = Auth::id();
                    $state->data_correccio = now();
                }
                $state->save();

                Notification::make()->success()->title('Correcció desada')->send();
                unset($this->table, $this->progress, $this->cards);
            });
    }

    /** Prorrogar un bloc: dates noves per a tots els seus checks, per a tota la classe (ExtendChecks). */
    public function extendAction(): Action
    {
        return Action::make('extend')
            ->label('Prorrogar')
            ->modalHeading(fn (array $arguments) => 'Prorrogar el bloc '.$this->visibleBlock($arguments)?->numero)
            ->modalDescription('Canvia les dates de tots els checks del bloc per a tota la classe, no només per a aquest alumne.')
            ->modalSubmitActionLabel('Prorrogar')
            ->schema(ExtendChecks::schema())
            ->fillForm(function (array $arguments) {
                // Si tots els checks del bloc tenen la mateixa data, es proposa aquesta.
                $checks = $this->blockChecks($this->visibleBlock($arguments));
                $common = fn (string $field) => $checks->map(fn (Check $c) => $c->{$field}?->toDateTimeString())->unique()->count() === 1
                    ? $checks->first()?->{$field}
                    : null;

                return ['actiu_fins' => $common('actiu_fins'), 'data_limit' => $common('data_limit')];
            })
            ->action(function (array $data, array $arguments) {
                /** @var User $user */
                $user = Auth::user();
                ExtendChecks::apply($this->blockChecks($this->visibleBlock($arguments)), $data, $user);
                unset($this->table, $this->progress, $this->cards, $this->blocks);
            });
    }

    /** Un bloc del mòdul triat (els arguments venen del navegador). */
    private function visibleBlock(array $arguments): ?Block
    {
        return $this->module()?->blocks()->find($arguments['block'] ?? 0);
    }

    /** @return Collection<int, Check> */
    private function blockChecks(?Block $block): Collection
    {
        return $block ? Check::whereIn('tasca_id', $block->tasks()->reorder()->select('id'))->withoutIncidents()->with('task.block')->get() : collect();
    }
}
