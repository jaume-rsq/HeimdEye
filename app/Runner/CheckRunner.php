<?php

namespace App\Runner;

use App\Enums\Executor as ExecutorType;
use App\Enums\RunOrigin;
use App\Jobs\RunCheck;
use App\Models\Check;
use App\Models\CheckVersion;
use App\Models\Module;
use App\Models\RunBatch;
use App\Models\Student;
use App\Models\User;
use App\Runner\Executors\AnsibleExecutor;
use App\Runner\Executors\Executor;
use App\Runner\Executors\LocalExecutor;
use App\Runner\Executors\SshExecutor;
use App\Support\Demo;
use App\Support\Library;
use App\Support\VariableResolver;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Throwable;

/**
 * Executa un check per a un alumne. run() només en retorna el resultat; launch() el posa a la cua
 * per als alumnes triats, igual que ActionRunner::launch: un treball per alumne amb la versió vigent.
 */
class CheckRunner
{
    public function __construct(
        private VariableResolver $resolver,
        private CodeValidator $validator,
    ) {}

    /**
     * Valida el check, crea el lot i posa a la cua un treball per alumne amb la versió vigent
     * (la de quan es llança, encara que després se'n desi una altra). Amb $sync, els treballs
     * s'executen ara mateix, un rere l'altre i sense reintents.
     *
     * @param  Collection<int, Student>  $students
     *
     * @throws InvalidArgumentException si el check no es pot executar
     */
    public function launch(Check $check, Collection $students, ?User $user = null, bool $sync = false, ?Module $context = null, array $hostTypes = []): RunBatch
    {
        $version = $check->currentVersion ?? throw new InvalidArgumentException('El check no té codi');
        $inContext = self::inContext($check, $context, $hostTypes);
        ActionRunner::assertSystem($check->sistema, $inContext->module, $hostTypes);
        $this->prepare($inContext, self::withHosts($inContext, $version, $hostTypes));
        Demo::consumeRuns($user, $students->count());

        $batch = RunBatch::create([
            'modul_id' => $inContext->module->id,
            'origen' => RunOrigin::Manual,
            'llancat_per' => $user?->id,
            'data_inici' => now(),
            'totals' => ['expected' => $students->count()],
        ]);

        // L'executor agent no connecta amb la instància: deixa la feina pendent perquè l'agent la
        // reculli (long poll) i l'executi, i en desi el resultat com un CheckRun normal.
        if ($check->executor === ExecutorType::Agent) {
            app(AgentDispatcher::class)->enqueueCheck($check, $version, $students, $user, $batch);

            return $batch;
        }

        foreach ($students as $student) {
            $job = new RunCheck($batch, $check, $student, $version, $hostTypes);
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

        return $batch;
    }

    /**
     * Afegeix un check d'un alumne a un lot que ja existeix (els checks de verificació d'una
     * acció): a la cua del servidor o, si és d'agent, com a feina pendent per a la instància.
     * Un check d'agent no es pot executar des d'un treball de la cua (desaria un error).
     */
    public function dispatchInto(RunBatch $batch, Check $check, Student $student, ?User $user = null): void
    {
        $version = $check->currentVersion;
        if ($version === null) {
            return;
        }

        if ($check->executor === ExecutorType::Agent) {
            app(AgentDispatcher::class)->enqueueCheck($check, $version, collect([$student]), $user, $batch);

            return;
        }

        dispatch(new RunCheck($batch, $check, $student, $version));
    }

    /**
     * Comprova que la versió es pot executar: executor implementat, paràmetres amb valor per
     * defecte, grups d'equips i secrets (CodeValidator).
     *
     * @throws InvalidArgumentException
     */
    public function prepare(Check $check, CheckVersion $version): void
    {
        Params::values($version->parametres);
        // L'agent no té un Executor síncron: s'encua i l'executa l'agent de la instància.
        if ($check->executor !== ExecutorType::Agent && self::executor($check->executor) === null) {
            throw new InvalidArgumentException("L'executor {$check->executor->value} encara no està implementat");
        }
        $this->validator->validate($check->module, $check->executor, $version->codi);
    }

    /** Executa la versió indicada (per provar un esborrany o la que s'ha posat a la cua) o la vigent. */
    public function run(Check $check, Student $student, ?CheckVersion $version = null): CheckResult
    {
        $version ??= $check->currentVersion;
        if ($version === null) {
            return CheckResult::error('El check no té codi');
        }

        if ($check->executor === ExecutorType::Agent) {
            return CheckResult::error('Els checks d\'agent no s\'executen des del servidor: s\'executen a la instància de l\'alumne quan l\'agent els recull. Llança\'ls des de la tasca o el check.');
        }

        $executor = self::executor($check->executor);
        if ($executor === null) {
            return CheckResult::error("L'executor {$check->executor->value} encara no està implementat");
        }

        $builder = new ContextBuilder($this->resolver);
        try {
            $context = $builder->build(
                $check->module,
                $student,
                $check->executor,
                $version->codi,
                $version->temps_max_seg,
                Params::values($version->parametres),
            );

            $result = $executor->execute($context);
            if ($check->executor !== ExecutorType::Ansible) {
                $result = $result->skippedIfAsked();
            }

            return $result->masked($context->mask);
        } catch (InvalidArgumentException $e) {
            return CheckResult::error($e->getMessage());
        } finally {
            $builder->cleanup();
        }
    }

    public static function executor(ExecutorType $type): ?Executor
    {
        return match ($type) {
            ExecutorType::Local => app(LocalExecutor::class),
            ExecutorType::Ssh => app(SshExecutor::class),
            ExecutorType::Ansible => app(AnsibleExecutor::class),
            default => null,
        };
    }

    /**
     * Un check de la biblioteca s'executa en un mòdul de context (alumnes, variables, equips i
     * secrets), i se li poden canviar els equips. Els altres, al seu mòdul i amb els seus equips.
     *
     * @param  list<string>  $hostTypes
     *
     * @throws InvalidArgumentException
     */
    public static function inContext(Check $check, ?Module $context, array $hostTypes = []): Check
    {
        if (! $check->module?->isLibrary()) {
            if (($context !== null && $context->id !== $check->module?->id) || $hostTypes !== []) {
                throw new InvalidArgumentException('Només els checks de la biblioteca es poden llançar en un altre mòdul o amb altres equips');
            }

            return $check;
        }
        if ($context === null || $context->isLibrary()) {
            throw new InvalidArgumentException('Un check de la biblioteca es llança triant un mòdul: tria\'n un');
        }

        return Library::inContext($check, $context);
    }

    /**
     * La versió amb els equips triats en lloc dels del codi (sense desar: només per executar-la).
     *
     * @param  list<string>  $hostTypes
     */
    public static function withHosts(Check $check, CheckVersion $version, array $hostTypes): CheckVersion
    {
        if ($hostTypes === []) {
            return $version;
        }

        return (clone $version)->forceFill(['codi' => HostsRewriter::rewrite($check->executor, $version->codi, $hostTypes)]);
    }
}
