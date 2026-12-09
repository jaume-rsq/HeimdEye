<?php

namespace App\Runner;

use App\Enums\ActionStatus;
use App\Enums\CheckStatus;
use App\Enums\Executor;
use App\Enums\HostSystem;
use App\Enums\RunOrigin;
use App\Jobs\RunAction;
use App\Models\Action;
use App\Models\ActionRun;
use App\Models\ActionVersion;
use App\Models\Check;
use App\Models\HostType;
use App\Models\Module;
use App\Models\RunBatch;
use App\Models\Student;
use App\Models\User;
use App\Runner\Ansible\AnsibleRunner;
use App\Support\Demo;
use App\Support\VariableResolver;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Throwable;

/**
 * Executa una acció sobre els alumnes i equips triats i en desa el resultat per alumne.
 *
 * Cada alumne és una execució a part (un ansible-playbook o un script per alumne), en un
 * treball de la cua propi: un alumne amb un error o un equip que no respon no afecta els altres,
 * i el temps màxim de la versió és per alumne.
 */
class ActionRunner
{
    public function __construct(
        private VariableResolver $resolver,
        private AnsibleRunner $ansible,
        private CodeValidator $validator,
    ) {}

    /**
     * Valida l'execució, crea el lot i posa a la cua un treball per alumne amb la versió vigent
     * (la de quan es llança, encara que després se'n desi una altra). Amb $sync, els treballs
     * s'executen ara mateix, un rere l'altre.
     *
     * @param  Collection<int, Student>  $students
     * @param  list<string>  $hostTypes  noms dels tipus d'equip; buit = tots els que fa servir el codi
     * @param  array<string, string>  $params
     *
     * @throws InvalidArgumentException si l'acció no es pot executar així
     */
    public function launch(Action $action, Collection $students, array $hostTypes = [], array $params = [], bool $checkMode = false, ?User $user = null, bool $sync = false, ?Module $context = null): RunBatch
    {
        $batch = $this->prepareBatch($action, $students, $hostTypes, $params, $user, $checkMode, $context);
        $this->dispatchBatch($batch, $action, $students, $hostTypes, $params, $user, $sync, $checkMode);

        return $batch;
    }

    /**
     * Primera meitat de launch(): valida l'execució i crea el lot, sense executar res encara.
     * Les incidències hi enllacen les seves files abans de dispatchBatch().
     *
     * Una acció de la biblioteca necessita un mòdul de context ($context): dona els alumnes, les
     * variables, els equips i els secrets. El lot és d'aquest mòdul, i les execucions el fan servir.
     *
     * @param  Collection<int, Student>  $students
     * @param  list<string>  $hostTypes
     * @param  array<string, string>  $params
     *
     * @throws InvalidArgumentException si l'acció no es pot executar així
     */
    public function prepareBatch(Action $action, Collection $students, array $hostTypes = [], array $params = [], ?User $user = null, bool $checkMode = false, ?Module $context = null): RunBatch
    {
        $version = $action->currentVersion ?? throw new InvalidArgumentException("L'acció no té codi");
        $module = self::contextModule($action, $context);
        $this->prepare($action, $version, $hostTypes, $params, $checkMode, $module);
        Demo::consumeRuns($user, $students->count());

        return RunBatch::create([
            'modul_id' => $module->id,
            'origen' => RunOrigin::Action,
            'llancat_per' => $user?->id,
            'data_inici' => now(),
            'totals' => ['expected' => $students->count(), 'es_simulacio' => $checkMode],
        ]);
    }

    /**
     * Segona meitat de launch(): posa a la cua (o encua per a l'agent) l'execució de cada alumne.
     *
     * @param  Collection<int, Student>  $students
     * @param  list<string>  $hostTypes
     * @param  array<string, string>  $params
     */
    public function dispatchBatch(RunBatch $batch, Action $action, Collection $students, array $hostTypes = [], array $params = [], ?User $user = null, bool $sync = false, bool $checkMode = false): void
    {
        $version = $action->currentVersion ?? throw new InvalidArgumentException("L'acció no té codi");
        $params = Params::values($version->parametres, $params);

        $verification = $checkMode ? null : $this->verificationBatch($batch, $version, $students->count(), $user);

        // L'executor agent no connecta amb els equips: deixa la feina pendent perquè l'agent de
        // cada instància la reculli (long poll) i l'executi. Els checks de verificació es llancen
        // quan arriba el resultat (AgentController).
        if ($action->executor === Executor::Agent) {
            app(AgentDispatcher::class)->enqueue($action, $version, $students, $params, $user, $batch, $verification, $hostTypes);

            return;
        }

        foreach ($students as $student) {
            $job = new RunAction($batch, $action, $version, $student, $hostTypes, $params, $checkMode, $user, $verification);
            if (! $sync) {
                dispatch($job);

                continue;
            }
            try {
                dispatch_sync($job);
            } catch (Throwable $e) {
                report($e); // el treball ja ho ha desat com a error; es continua amb el següent alumne
            }
        }
    }

    /**
     * Executa una versió per a un alumne i en retorna el resultat sense desar.
     *
     * @param  list<string>  $hostTypes
     * @param  array<string, string>  $params  valors ja validats amb Params::values
     * @param  ?Module  $module  el mòdul de context (per defecte, el de l'acció)
     */
    public function runFor(Action $action, ActionVersion $version, Student $student, array $hostTypes = [], array $params = [], bool $checkMode = false, ?Module $module = null): ActionRun
    {
        $startedAt = now();
        $builder = new ContextBuilder($this->resolver);
        try {
            $module = self::contextModule($action, $module);
            $code = self::launchCode($action, $version->codi, $hostTypes);
            $context = $builder->build($module, $student, $action->executor, $code, $version->temps_max_seg, $params, $checkMode, $hostTypes ?: null);
            // Els paràmetres tal com els ha rebut l'alumne, ja calculats amb les seves variables.
            $params = array_intersect_key($context->extraVars, $params);
            $fields = $action->executor === Executor::Ansible
                ? $this->runAnsible($context)
                : $this->runScript($action->executor, $context);
        } catch (InvalidArgumentException $e) {
            $fields = ['estat' => ActionStatus::Error, 'sortida' => $e->getMessage()];
        } finally {
            $builder->cleanup();
        }

        $run = new ActionRun([
            'accio_id' => $action->id,
            'versio_accio_id' => $version->id,
            'alumne_id' => $student->id,
            'es_simulacio' => $checkMode,
            'parametres' => $params ?: null,
            ...$fields,
            'data_inici' => $startedAt,
            'data_fi' => now(),
        ]);
        $run->setRelation('student', $student);

        return $run;
    }

    /**
     * Prova una versió (també un esborrany sense desar, i d'una acció encara sense desar)
     * i en retorna el resultat per alumne sense desar res ni llançar els checks de verificació.
     *
     * @param  Collection<int, Student>  $students
     * @param  list<string>  $hostTypes
     * @param  array<string, string>  $params
     * @return list<ActionRun> execucions sense desar
     *
     * @throws InvalidArgumentException si l'acció no es pot executar així
     */
    public function preview(Action $action, ActionVersion $version, Collection $students, array $hostTypes = [], array $params = [], bool $checkMode = false, ?Module $context = null): array
    {
        if ($action->executor === Executor::Agent) {
            throw new InvalidArgumentException('Les accions d\'agent no es poden previsualitzar al servidor: s\'executen a la instància de l\'alumne quan l\'agent les recull.');
        }
        $params = $this->prepare($action, $version, $hostTypes, $params, $checkMode, $context);

        return $students->map(fn (Student $student) => $this->runFor($action, $version, $student, $hostTypes, $params, $checkMode, $context))->values()->all();
    }

    /**
     * Valida l'execució (codi, equips triats i paràmetres) i retorna els valors dels paràmetres.
     *
     * @param  list<string>  $hostTypes
     * @param  array<string, string>  $params
     * @return array<string, string>
     */
    public function prepare(Action $action, ActionVersion $version, array $hostTypes, array $params, bool $checkMode, ?Module $context = null): array
    {
        $params = Params::values($version->parametres, $params);
        if ($checkMode && $action->executor !== Executor::Ansible) {
            throw new InvalidArgumentException('Només es poden simular les accions d\'Ansible');
        }
        if (! in_array($action->executor, [Executor::Ansible, Executor::Ssh, Executor::Local, Executor::Agent], true)) {
            throw new InvalidArgumentException("L'executor {$action->executor->value} encara no està implementat");
        }

        $module = self::contextModule($action, $context);
        // Acció genèrica ("triar_abans_executar"): es valida el codi ja amb els equips triats.
        // A la biblioteca, els equips triats substitueixen els del codi.
        $code = HostsRewriter::forLaunch($action->executor, self::launchCode($action, $version->codi, $hostTypes), $hostTypes);
        // Amb l'agent, els rols de "# hosts:" no són tipus d'equip del mòdul: només es valida el codi.
        if ($action->executor === Executor::Agent) {
            $this->validator->validate($module, $action->executor, $code);

            return $params;
        }
        if ($unknown = array_diff($hostTypes, $module->visibleHostTypes()->pluck('nom')->all())) {
            throw new InvalidArgumentException('No existeix el tipus d\'equip '.implode(', ', $unknown));
        }
        self::assertSystem($action->sistema, $module, $hostTypes);
        $this->validator->validate($module, $action->executor, $code);
        $types = $this->validator->hostTypes($module, $action->executor, $code);
        if ($types !== null && $hostTypes !== [] && $types->whereIn('nom', $hostTypes)->isEmpty()) {
            throw new InvalidArgumentException('Cap dels tipus d\'equip triats no és dels que fa servir el codi ('.$types->pluck('nom')->implode(', ').')');
        }
        if ($action->executor === Executor::Ssh && ($wrong = $types?->reject(fn (HostType $t) => $t->connectsBySsh())->pluck('nom')->all())) {
            throw new InvalidArgumentException('Amb ssh no es pot anar a '.implode(', ', $wrong).': no s\'hi connecta per SSH');
        }

        return $params;
    }

    /** @return array<string, mixed> camps de l'execució */
    private function runAnsible(ExecutionContext $context): array
    {
        $result = $this->ansible->run($context->files, $context->code, $context->inventory ?? [], $context->extraVars, $context->checkMode, $context->timeout);
        $summary = $result->summarize($context->hosts);

        return [
            'estat' => $summary['status'],
            'ok' => $summary['ok'],
            'changed' => $summary['changed'],
            'failed' => $summary['failed'],
            'sortida' => Masker::mask(trim($summary['message']."\n\n".$summary['output']), $context->mask),
        ];
    }

    /** @return array<string, mixed> camps de l'execució */
    private function runScript(Executor $executor, ExecutionContext $context): array
    {
        $result = CheckRunner::executor($executor)->execute($context)->masked($context->mask);

        return [
            'estat' => match ($result->status) {
                CheckStatus::Pass => ActionStatus::Ok,
                CheckStatus::Fail => ActionStatus::Failed,
                CheckStatus::Unavailable => ActionStatus::Unavailable,
                CheckStatus::Timeout => ActionStatus::Timeout,
                CheckStatus::Error => ActionStatus::Error,
            },
            'sortida' => trim($result->message."\n\n".$result->output),
        ];
    }

    /** Lot dels checks que confirmen l'efecte de l'acció; cada alumne hi afegeix els seus en acabar. */
    private function verificationBatch(RunBatch $batch, ActionVersion $version, int $students, ?User $user): ?RunBatch
    {
        $checks = Check::whereIn('id', $version->checks_verificacio ?? [])->count();
        if ($checks === 0) {
            return null;
        }

        return RunBatch::create([
            'modul_id' => $batch->modul_id,
            'origen' => RunOrigin::Manual,
            'llancat_per' => $user?->id,
            'data_inici' => now(),
            'totals' => ['expected' => $checks * $students],
        ]);
    }

    /**
     * El mòdul que dona alumnes, variables, equips i secrets: el de l'acció o, si és de la
     * biblioteca (que no en té), el mòdul de context triat en llançar-la.
     *
     * @throws InvalidArgumentException
     */
    public static function contextModule(Action $action, ?Module $context = null): Module
    {
        if (! $action->module?->isLibrary()) {
            if ($context !== null && $context->id !== $action->modul_id) {
                throw new InvalidArgumentException('Només les accions de la biblioteca es poden llançar en un altre mòdul');
            }

            return $action->module;
        }
        if ($context === null || $context->isLibrary()) {
            throw new InvalidArgumentException('Una acció de la biblioteca es llança triant un mòdul: tria\'n un');
        }

        return $context;
    }

    /**
     * A la biblioteca, els tipus d'equip triats en llançar substitueixen els del codi (també si no
     * és genèrica). Fora de la biblioteca, el codi tal com és: els triats només en filtren els equips.
     *
     * @param  list<string>  $hostTypes
     */
    public static function launchCode(Action $action, string $code, array $hostTypes): string
    {
        if ($hostTypes === [] || ! $action->module?->isLibrary() || HostsRewriter::choosesAtLaunch($action->executor, $code)) {
            return $code;
        }

        return HostsRewriter::rewrite($action->executor, $code, $hostTypes);
    }

    /**
     * Els tipus d'equip triats han de ser del sistema de l'element (o no dir-ne cap).
     *
     * @param  list<string>  $hostTypes
     *
     * @throws InvalidArgumentException
     */
    public static function assertSystem(?HostSystem $system, Module $module, array $hostTypes): void
    {
        $wrong = $module->visibleHostTypes()->whereIn('nom', $hostTypes)
            ->reject(fn (HostType $t) => HostSystem::fits($system, $t->sistema))
            ->pluck('nom')->all();
        if ($wrong !== []) {
            throw new InvalidArgumentException('És per a '.$system->getLabel().' i '.implode(', ', $wrong).' no ho és');
        }
    }
}
