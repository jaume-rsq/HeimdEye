<?php

namespace App\Console\Commands;

use App\Enums\Executor;
use App\Enums\RunOrigin;
use App\Jobs\RunCheck;
use App\Models\AcademicYear;
use App\Models\Check;
use App\Models\Module;
use App\Models\RunBatch;
use App\Models\Student;
use App\Runner\CheckResult;
use App\Runner\CheckRunner;
use App\Runner\ResultRecorder;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

class RunChecks extends Command
{
    protected $signature = 'heimdeye:run
        {--module= : Codi del mòdul (per defecte, tots els del curs actual)}
        {--block= : Número de bloc}
        {--check=* : Id de check; s\'executa encara que no estigui actiu}
        {--student=* : Usuari o número de taula de l\'alumne}
        {--nightly : Execució nocturna: tot a la cua}
        {--queue : Envia les execucions a la cua en lloc d\'executar-les ara}
        {--dry : Prova: mostra els resultats però no desa res}';

    protected $description = 'Executa els checks actius sobre els alumnes matriculats';

    public function handle(CheckRunner $runner, ResultRecorder $recorder): int
    {
        $queued = $this->option('nightly') || $this->option('queue');
        $origin = $this->option('nightly') ? RunOrigin::Nightly : RunOrigin::Manual;
        $rows = [];
        $foundChecks = $foundStudents = false;

        foreach ($this->modules() as $module) {
            $checks = $this->checks($module);
            $students = $this->students($module);
            $foundChecks = $foundChecks || $checks->isNotEmpty();
            $foundStudents = $foundStudents || $students->isNotEmpty();
            if ($checks->isEmpty() || $students->isEmpty()) {
                continue;
            }

            $batch = $this->option('dry') ? null : RunBatch::create([
                'modul_id' => $module->id,
                'origen' => $origin,
                'data_inici' => now(),
                'totals' => ['expected' => $checks->count() * $students->count()],
            ]);

            foreach ($checks as $check) {
                foreach ($students as $student) {
                    if ($batch && $queued) {
                        RunCheck::dispatch($batch, $check, $student);

                        continue;
                    }

                    // A mà no hi ha reintents: el resultat es desa tal com surt.
                    try {
                        $result = $runner->run($check, $student, $check->currentVersion);
                    } catch (Throwable $e) {
                        report($e);
                        $result = CheckResult::error("No s'ha pogut executar: ".($e->getMessage() ?: 'error desconegut'));
                    }
                    if ($batch) {
                        $recorder->record($batch, $check, $student, $result, $check->currentVersion);
                    }

                    $rows[] = [$student->usuari, $check->id.' '.$check->nom, $result->status->value, $result->message, $result->durationMs];
                }
            }

            if ($batch && ! $queued) {
                $batch->refreshTotals();
            }
            if ($batch && $queued) {
                $this->info("Lot {$batch->id} ({$module->codi}): {$batch->totals['expected']} execucions a la cua");
            }
        }

        if ($rows) {
            $this->table(['Alumne', 'Check', 'Estat', 'Missatge', 'ms'], $rows);
        } elseif (! $queued) {
            $this->warn(match (true) {
                ! $foundChecks => $this->option('check') ? 'No s\'ha trobat cap dels checks indicats' : 'No hi ha cap check actiu per executar',
                ! $foundStudents => $this->option('student') ? 'No s\'ha trobat cap dels alumnes indicats (usuari o número de taula)' : 'No hi ha cap alumne actiu matriculat',
                default => 'Els checks i els alumnes trobats són de mòduls diferents',
            });
        }

        return self::SUCCESS;
    }

    /**
     * Mòduls del curs actual. Els d'aula i la biblioteca mai no tenen checks automàtics.
     *
     * @return Collection<int, Module>
     */
    private function modules(): Collection
    {
        if ($code = $this->option('module')) {
            $modules = Module::where('codi', $code)
                ->whereHas('academicYear', fn (Builder $q) => $q->where('es_actual', true))
                ->get();
        } else {
            $modules = AcademicYear::where('es_actual', true)->first()?->modules ?? collect();
        }

        return $modules->reject(fn (Module $m) => $m->isClassroom() || $m->isLibrary())->values();
    }

    /** @return Collection<int, Check> */
    private function checks(Module $module): Collection
    {
        $query = Check::query()
            ->with(['currentVersion', 'task.block.module.access'])
            ->whereHas('task.block', fn (Builder $q) => $q
                ->where('modul_id', $module->id)
                ->when($this->option('block'), fn (Builder $q, $number) => $q->where('numero', $number)));

        // Els checks d'agent no entren al escombrat automàtic (ni nocturn): necessiten una
        // instància efímera connectada i es llancen a mà des de HeimdEye. Els d'incidència tampoc:
        // els llança el seguiment de la incidència. Amb --check es respecten.
        return $this->option('check')
            ? $query->whereIn('id', $this->option('check'))->get()
            : $query->where('executor', '!=', Executor::Agent)->withoutIncidents()->activeOn()->get();
    }

    /** @return Collection<int, Student> */
    private function students(Module $module): Collection
    {
        return $module->students()
            ->where('es_actiu', true)
            ->when($this->option('student'), fn (Builder $q, $keys) => $q->where(fn (Builder $q) => $q
                ->whereIn('usuari', $keys)
                ->orWhereIn('ordre', array_filter($keys, 'ctype_digit'))))
            ->get();
    }
}
