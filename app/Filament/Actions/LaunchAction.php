<?php

namespace App\Filament\Actions;

use App\Enums\ActionStatus;
use App\Enums\Executor;
use App\Enums\HostSystem;
use App\Filament\Forms\RowPicker;
use App\Filament\Resources\Actions\ActionResource;
use App\Filament\Resources\Deployments\DeploymentResource;
use App\Models\Action as ActionModel;
use App\Models\HostType;
use App\Models\Module;
use App\Models\Student;
use App\Runner\ActionRunner;
use App\Runner\AgentEditorTests;
use App\Runner\CodeValidator;
use App\Runner\DeploymentRunner;
use App\Runner\HostsRewriter;
use App\Support\ActionSummary;
use App\Support\Library;
use App\Support\VariableResolver;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Botons Executar i Simular d'una acció: triar alumnes, equips i paràmetres i posar-la a la cua.
 * Una acció de la biblioteca es llança en un mòdul que es tria al formulari, sense copiar-la.
 * Amb un sol alumne, els paràmetres es mostren calculats per a ell i es poden modificar.
 * El formulari (schema, defaults, givenParams) també el fa servir l'editor per provar esborranys.
 */
class LaunchAction
{
    /**
     * @param  bool  $outdated  botó «Executar amb la vN»: només surt si hi ha alumnes que han
     *                          rebut bé una versió anterior, i ja els porta marcats
     */
    public static function make(bool $simulate = false, bool $outdated = false): Action
    {
        return Action::make($simulate ? 'simular' : ($outdated ? 'actualitzar' : 'executar'))
            ->label(fn (ActionModel $record) => match (true) {
                $simulate => 'Simular',
                $outdated => 'Executar amb la v'.$record->currentVersion?->versio,
                default => 'Executar',
            })
            ->icon($simulate ? Heroicon::OutlinedBeaker : ($outdated ? Heroicon::OutlinedArrowPath : Heroicon::OutlinedPlay))
            ->color($simulate ? 'info' : ($outdated ? 'success' : 'warning'))
            ->visible(fn (ActionModel $record) => match (true) {
                $simulate => $record->executor === Executor::Ansible,
                $outdated => ! $record->module?->isLibrary() && ActionSummary::outdatedStudentIds($record) !== [],
                default => true,
            })
            ->disabled(fn (ActionModel $record) => $record->currentVersion === null)
            ->modalHeading(fn (ActionModel $record) => ($simulate ? 'Simular ' : 'Executar ').$record->nom)
            ->modalDescription(fn (ActionModel $record) => match (true) {
                $simulate => 'Ansible s\'executa amb --check --diff: no es canvia res als equips.',
                (bool) $record->module?->isLibrary() => 'Acció de la biblioteca: tria el mòdul on s\'executa (en dona els alumnes, les variables, els equips i els secrets) i els equips. No es copia res al mòdul.',
                $record->es_incidencia => 'Atenció: és una acció d\'avaria. Trencarà els equips dels alumnes triats i no quedarà com a incidència. Per deixar-ne constància, llança-la des d\'Incidències.',
                default => 'Es canviaran els equips dels alumnes triats.',
            })
            ->modalSubmitActionLabel($simulate ? 'Simular' : 'Executar')
            ->modalWidth('4xl')
            ->schema(fn (ActionModel $record) => [
                ...($record->module?->isLibrary()
                    ? self::librarySchema($record, $record->currentVersion?->parametres ?? [], $record->currentVersion?->codi ?? '')
                    : self::schema($record, $record->currentVersion?->parametres ?? [], $record->currentVersion?->codi ?? '')),
                ...($simulate ? [] : self::deploymentFields()),
            ])
            ->fillForm(fn (ActionModel $record) => [
                ...self::fill($record->currentVersion?->parametres ?? []),
                ...($record->module?->isLibrary() ? ['context' => array_key_first(Library::targetModules())] : []),
                ...($simulate ? [] : ['desplegar' => false, ...DeploymentFields::fill()]),
                ...($outdated ? ['alumnes' => array_map('strval', ActionSummary::outdatedStudentIds($record))] : []),
            ])
            ->action(function (ActionModel $record, array $data, Action $action) use ($simulate) {
                $version = $record->currentVersion;
                $given = self::givenParams($version->parametres ?? [], $data);

                if (! $simulate && ($data['desplegar'] ?? false)) {
                    self::startDeployment($record, $data, $given, $action);

                    return;
                }

                try {
                    $students = Student::whereKey(array_map('intval', $data['alumnes']))->orderBy('ordre')->get();
                    app(ActionRunner::class)->launch($record, $students, $data['equips'] ?? [], $given, $simulate, auth()->user(), context: self::context($record, $data));
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                    $action->halt();
                }
                $ids = $students->modelKeys();

                Notification::make()
                    ->success()
                    ->title(($simulate ? 'Simulació' : 'Execució').' a la cua per a '.count($ids).' alumnes')
                    ->body($simulate
                        ? "Versió {$version->versio}. El resultat apareix aquí quan acaba; no queda a l'historial."
                        : "Versió {$version->versio}. El resultat apareix a l'historial quan acaba.")
                    ->send();

                if ($record->executor === Executor::Agent) {
                    self::warnMissingInstances($students, $version->codi, $record->agentExpirySeconds());
                }

                $action->redirect(ActionResource::getUrl('runs', ['record' => $record, ...($simulate ? ['simulacio' => 1] : [])]));
            });
    }

    /**
     * Casella «Fins que tots estiguin bé»: en lloc d'executar un cop, crea un desplegament que va
     * reintentant els alumnes que no estan bé, cada interval i fins al límit, amb la versió vigent.
     *
     * @return list<Component>
     */
    public static function deploymentFields(): array
    {
        return [
            Toggle::make('desplegar')
                ->label('Fins que tots estiguin bé')
                ->helperText('Crea un desplegament: es torna a llançar sola als alumnes que fallen, amb la darrera versió de l\'acció, fins que tots estiguin bé.')
                ->live(),
            Fieldset::make('Desplegament')
                ->visible(fn (Get $get) => (bool) $get('desplegar'))
                ->columns(3)
                ->schema(DeploymentFields::fields()),
        ];
    }

    /** @param  array<string, string>  $given */
    private static function startDeployment(ActionModel $record, array $data, array $given, Action $action): void
    {
        $students = Student::whereKey(array_map('intval', $data['alumnes']))->orderBy('ordre')->get();
        $minutes = DeploymentFields::minutes($data);
        $until = DeploymentFields::until($data);

        try {
            $deployment = app(DeploymentRunner::class)->start($record, $students, $data['equips'] ?? [], $given, $minutes, $until, auth()->user(), self::context($record, $data));
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            $action->halt();
        }

        Notification::make()
            ->success()
            ->title('Desplegament creat per a '.$students->count().' alumnes')
            ->body('Primer intent a la cua amb la v'.$record->currentVersion->versio.'. Els que fallin es tornaran a provar cada '.$deployment->intervalLabel().'.')
            ->send();
        if ($record->executor === Executor::Agent) {
            self::warnMissingInstances($students, $record->currentVersion->codi, $record->agentExpirySeconds());
        }

        $action->redirect(DeploymentResource::getUrl('view', ['record' => $deployment]));
    }

    /**
     * Amb l'agent, avisa dels alumnes que ara no tenen cap instància activa amb els rols del codi:
     * la feina els queda pendent i caduca si l'agent no la recull a temps.
     *
     * @param  Collection<int, Student>  $students
     */
    public static function warnMissingInstances(Collection $students, string $code, int $expirySeconds): void
    {
        $missing = AgentEditorTests::studentsWithoutInstance($students, $code);
        if ($missing->isEmpty()) {
            return;
        }

        Notification::make()
            ->warning()
            ->title($missing->count().' alumnes no tenen cap instància activa')
            ->body($missing->implode("\n")."\n\nLa feina els espera ".intdiv($expirySeconds, 60).' min; si l\'agent no la recull, caduca.')
            ->persistent()
            ->send();
    }

    /**
     * Camps per triar alumnes, equips i valors dels paràmetres declarats. El selector d'equips
     * només surt amb ssh i Ansible (amb l'agent i en local no filtra res) i només amb els tipus
     * d'equip que fa servir el codi, si n'hi ha més d'un.
     *
     * @param  list<array<string, mixed>>  $declared
     */
    public static function schema(ActionModel $record, array $declared, string $code = ''): array
    {
        $students = $record->module->students()->where('es_actiu', true)->orderBy('ordre')->get();
        $hostTypes = self::codeHostTypes($record, $code);
        // Acció genèrica: els equips es trien ara (obligatori), entre els compatibles amb l'executor.
        $choose = HostsRewriter::choosesAtLaunch($record->executor, $code);

        return [
            self::studentPicker($students, $record, $code)
                ->required()
                ->live()
                ->hintAction(
                    Action::make('fallats')
                        ->label('Els que han fallat')
                        ->visible($record->exists)
                        ->action(fn (Set $set) => $set('alumnes', self::failedStudentIds($record))),
                )
                ->afterStateUpdated(fn (?array $state, Set $set) => self::fillParams($record, $declared, $state ?? [], $set)),
            TagsInput::make('equips')
                ->label('Rols (hostname de les instàncies)')
                ->helperText('L\'acció és genèrica: tria a quins rols va.')
                ->required()
                ->visible($choose && $record->executor === Executor::Agent),
            RowPicker::make('equips')
                ->label('Tipus d\'equip')
                ->helperText($choose
                    ? 'L\'acció és genèrica: tria on s\'executa. Només surten els equips compatibles amb l\'executor.'
                    : 'Cap marcat = tots els que fa servir el codi.')
                ->required($choose)
                ->headers(['Tipus', 'Grup Ansible', 'Únic', 'Nom de host', 'Adreça', 'Accés'])
                ->rows($hostTypes->mapWithKeys(fn (HostType $t) => [$t->nom => [
                    $t->nom, $t->grup_ansible, $t->isUnique() ? 'sí' : 'no', $t->nom_host, $t->adreca, $t->access?->clau ?? '—',
                ]])->all())
                ->visible($choose ? $record->executor !== Executor::Agent : $hostTypes->count() > 1),
            Fieldset::make('Paràmetres')
                ->visible($declared !== [])
                ->schema(array_map(fn (array $p) => TextInput::make("parametres.{$p['name']}")
                    ->label($p['label'] ?? $p['name'])
                    ->helperText(filled($p['default'] ?? null) ? "Per defecte: {$p['default']}" : 'Sense valor per defecte')
                    ->required(blank($p['default'] ?? null)), $declared)),
        ];
    }

    /** Mòdul de context triat al formulari (només a la biblioteca). */
    private static function context(ActionModel $record, array $data): ?Module
    {
        return $record->module?->isLibrary() ? Module::regular()->find($data['context'] ?? null) : null;
    }

    /**
     * Formulari d'una acció de la biblioteca: el mòdul de context (alumnes, variables, equips i
     * secrets), els alumnes i els tipus d'equip d'aquell mòdul on va. Els tipus triats substitueixen
     * els del codi; si el codi és genèric, cal triar-ne.
     *
     * @param  list<array<string, mixed>>  $declared
     * @return list<Component>
     */
    public static function librarySchema(ActionModel $record, array $declared, string $code = ''): array
    {
        $choose = HostsRewriter::choosesAtLaunch($record->executor, $code);

        return [
            Select::make('context')
                ->label('Mòdul')
                ->helperText('On s\'executa: en dona els alumnes, les variables, els equips i els secrets.')
                ->options(fn () => Library::targetModules())
                ->required()
                ->live()
                ->afterStateUpdated(function (Set $set) {
                    $set('alumnes', []);
                    $set('equips', []);
                }),
            RowPicker::make('alumnes')
                ->label('Alumnes')
                ->required()
                ->headers(['Ordre', 'Usuari', 'Nom', 'X'])
                ->rows(fn (Get $get) => ($module = Module::regular()->find($get('context')))
                    ? self::studentRows($module->students()->where('es_actiu', true)->orderBy('ordre')->get())
                    : []),
            TagsInput::make('equips')
                ->label('Rols (hostname de les instàncies)')
                ->helperText($choose ? 'L\'acció és genèrica: tria a quins rols va.' : 'Buit = els del codi.')
                ->required($choose)
                ->visible($record->executor === Executor::Agent),
            RowPicker::make('equips')
                ->label('Tipus d\'equip')
                ->helperText($choose
                    ? 'L\'acció és genèrica: tria on s\'executa. Només surten els equips del mòdul compatibles amb l\'executor.'
                    : 'Substitueixen els del codi. Cap marcat = els del codi.')
                ->required($choose)
                ->headers(['Tipus', 'Grup Ansible', 'Únic', 'Nom de host', 'Adreça', 'Accés'])
                ->rows(fn (Get $get) => ($module = Module::regular()->find($get('context')))
                    ? self::compatibleHostTypes($module, $record->executor, $record->sistema)->mapWithKeys(fn (HostType $t) => [$t->nom => [
                        $t->nom, $t->grup_ansible, $t->isUnique() ? 'sí' : 'no', $t->nom_host, $t->adreca, $t->access?->clau ?? '—',
                    ]])->all()
                    : [])
                ->visible(in_array($record->executor, [Executor::Ssh, Executor::Ansible], true)),
            Fieldset::make('Paràmetres')
                ->visible($declared !== [])
                ->schema(array_map(fn (array $p) => TextInput::make("parametres.{$p['name']}")
                    ->label($p['label'] ?? $p['name'])
                    ->helperText(filled($p['default'] ?? null) ? "Per defecte: {$p['default']}" : 'Sense valor per defecte')
                    ->required(blank($p['default'] ?? null)), $declared)),
        ];
    }

    /**
     * Tipus d'equip d'un mòdul on pot anar un codi d'aquest executor (amb ssh, només els que hi
     * connecten per SSH) i, si l'element diu un sistema, d'aquest sistema o sense.
     *
     * @return Collection<int, HostType>
     */
    public static function compatibleHostTypes(Module $module, Executor $executor, ?HostSystem $system = null): Collection
    {
        return $module->visibleHostTypes()
            ->filter(fn (HostType $t) => ($executor !== Executor::Ssh || $t->connectsBySsh()) && HostSystem::fits($system, $t->sistema))
            ->values();
    }

    /**
     * Tipus d'equip on pot anar el codi (els del "# hosts:" o dels plays): només amb ssh i Ansible.
     * Buit si el codi encara no és vàlid (ho dirà en llançar-lo).
     *
     * @return Collection<string, HostType>
     */
    private static function codeHostTypes(ActionModel $record, string $code): Collection
    {
        if (! in_array($record->executor, [Executor::Ssh, Executor::Ansible], true)) {
            return collect();
        }
        // Acció genèrica: tots els del mòdul que hi encaixen (amb ssh, només els que van per SSH).
        if (HostsRewriter::choosesAtLaunch($record->executor, $code)) {
            return self::compatibleHostTypes($record->module, $record->executor, $record->sistema);
        }

        try {
            return app(CodeValidator::class)->hostTypes($record->module, $record->executor, $code) ?? collect();
        } catch (InvalidArgumentException) {
            return collect();
        }
    }

    /** @param  list<array<string, mixed>>  $declared */
    public static function fill(array $declared): array
    {
        return ['alumnes' => [], 'equips' => [], 'parametres' => self::defaults($declared)];
    }

    /**
     * Només els paràmetres que difereixen del valor per defecte.
     *
     * @param  list<array<string, mixed>>  $declared
     * @return array<string, string>
     */
    public static function givenParams(array $declared, array $data): array
    {
        $defaults = self::defaults($declared);

        return array_filter(
            array_map('strval', $data['parametres'] ?? []),
            fn (string $value, string $name) => $value !== ($defaults[$name] ?? ''),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $declared
     * @return array<string, string>
     */
    private static function defaults(array $declared): array
    {
        return collect($declared)
            ->mapWithKeys(fn (array $p) => [$p['name'] => (string) ($p['default'] ?? '')])
            ->all();
    }

    /** Amb un sol alumne, valors calculats amb les seves variables; si no, els valors per defecte. */
    private static function fillParams(ActionModel $record, array $declared, array $studentIds, Set $set): void
    {
        $resolver = app(VariableResolver::class);
        $vars = null;
        if (count($studentIds) === 1 && $student = Student::find(reset($studentIds))) {
            $vars = $resolver->resolve($student, $record->module);
        }

        foreach (self::defaults($declared) as $name => $default) {
            $set("parametres.{$name}", $vars === null ? $default : $resolver->render($default, $vars));
        }
    }

    /**
     * Taula d'alumnes per triar: taula, usuari, nom, X i, si l'acció ja existeix, el darrer estat real.
     *
     * @param  Collection<int, Student>  $students
     */
    public static function studentPicker(Collection $students, ?ActionModel $record = null, string $code = ''): RowPicker
    {
        // Amb l'agent, si l'alumne té ara la instància activa amb els rols del codi.
        $agent = $record?->executor === Executor::Agent && $code !== '';
        $last = [];
        if ($record?->exists) {
            $latest = DB::table('execucions_accio')
                ->where('accio_id', $record->id)
                ->where('es_simulacio', false)
                ->groupBy('alumne_id')
                ->selectRaw('max(id)');
            $last = $record->runs()->whereIn('id', $latest)->get()->mapWithKeys(fn ($run) => [
                $run->alumne_id => $run->estat->value.' · '.$run->data_inici?->format('d/m H:i'),
            ])->all();
        }

        return RowPicker::make('alumnes')
            ->label('Alumnes')
            ->headers(['Ordre', 'Usuari', 'Nom', 'X', ...($agent ? ['Instància activa'] : []), ...($record?->exists ? ['Darrera execució'] : [])])
            ->rows($students->mapWithKeys(fn (Student $s) => [$s->id => [
                $s->orderLabel(),
                $s->usuari,
                $s->nom_complet,
                ($s->variables['x'] ?? ''),
                ...($agent ? [($missing = AgentEditorTests::missingRoles($s, $code)) ? 'no ('.implode(', ', $missing).')' : 'sí'] : []),
                ...($record?->exists ? [$last[$s->id] ?? 'mai'] : []),
            ]])->all());
    }

    /**
     * @param  Collection<int, Student>  $students
     * @return array<int, list<string>>
     */
    private static function studentRows(Collection $students): array
    {
        return $students->mapWithKeys(fn (Student $s) => [$s->id => [$s->orderLabel(), $s->usuari, $s->nom_complet, ($s->variables['x'] ?? '')]])->all();
    }

    /** Alumnes la darrera execució real dels quals ha fallat. */
    private static function failedStudentIds(ActionModel $record): array
    {
        $latest = DB::table('execucions_accio')
            ->where('accio_id', $record->id)
            ->where('es_simulacio', false)
            ->groupBy('alumne_id')
            ->selectRaw('max(id)');

        return $record->runs()
            ->whereIn('id', $latest)
            ->whereIn('estat', ActionStatus::failureValues())
            ->pluck('alumne_id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }
}
