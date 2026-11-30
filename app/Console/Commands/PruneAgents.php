<?php

namespace App\Console\Commands;

use App\Enums\ActionStatus;
use App\Enums\CheckStatus;
use App\Models\ActionRun;
use App\Models\AgentInstance;
use App\Models\AgentTask;
use App\Models\ConsoleSession;
use App\Runner\AgentEditorTests;
use App\Runner\AgentWork;
use App\Runner\CheckResult;
use App\Runner\Incidents\IncidentTracker;
use App\Runner\ResultRecorder;
use Illuminate\Console\Command;

/**
 * Manteniment de les instàncies d'agent i la seva feina:
 *
 * - marca inactives les instàncies que fa estona que no envien batec (cada long poll compta), tret
 *   de les que tenen una feina recollida dins del seu temps (mentre l'executa, l'agent no fa long
 *   poll; les peticions de consola i els resultats també compten com a batec);
 * - quan una instància passa a inactiva, cancel·la les feines que tenia en curs (accions i checks);
 * - caduca les feines que ningú no ha recollit dins la seva finestra (i les avaries que en depenen);
 * - tanca les feines recollides que han passat del seu temps sense resultat (feines perdudes).
 *
 * Es programa cada minut (routes/console.php).
 */
class PruneAgents extends Command
{
    protected $signature = 'heimdeye:agent-prune';

    protected $description = 'Marca inactives les instàncies sense batec i caduca la feina pendent';

    public function handle(ResultRecorder $recorder, AgentEditorTests $editorTests, IncidentTracker $incidents): int
    {
        $limit = now()->subSeconds((int) config('heimdeye.agent.inactive_after_seconds', 300));

        $stale = AgentInstance::query()
            ->where('estat', 'activa')
            ->where(fn ($q) => $q->whereNull('darrer_batec')->orWhere('darrer_batec', '<', $limit))
            ->get()
            ->reject(fn (AgentInstance $instance) => AgentWork::busy($instance));

        foreach ($stale as $instance) {
            // Si l'agent ja no respon, s'aturen les feines que tenia en curs.
            ActionRun::query()
                ->where('instancia_id', $instance->id)
                ->where('estat', ActionStatus::Pendent)
                ->update(['estat' => ActionStatus::Caducada, 'data_fi' => now(), ...AgentWork::CLEARED]);
            AgentTask::query()
                ->where('instancia_id', $instance->id)
                ->where('estat', 'enviada')
                ->get()
                ->each(fn (AgentTask $feina) => $this->closeCheck($recorder, $feina, 'La instància ha deixat de respondre abans de tornar el resultat'));
            $editorTests->expire($instance->id);
            // Les consoles obertes d'una instància que ja no respon es tanquen.
            ConsoleSession::query()
                ->where('instancia_id', $instance->id)
                ->where('estat', '!=', 'tancada')
                ->update(['estat' => 'tancada', 'data_fi' => now()]);
            $instance->update(['estat' => 'inactiva']);
        }

        // Consoles actives sense activitat des de fa massa estona: es tanquen.
        $idleLimit = now()->subSeconds((int) config('heimdeye.agent.console_idle_seconds', 600));
        $idleConsoles = ConsoleSession::query()
            ->where('estat', 'activa')
            ->where(fn ($q) => $q->whereNull('darrera_activitat')->orWhere('darrera_activitat', '<', $idleLimit))
            ->update(['estat' => 'tancada', 'data_fi' => now()]);

        $expired = ActionRun::query()
            ->where('estat', ActionStatus::Pendent)
            ->whereNull('recollit_a')
            ->whereNotNull('caduca_a')
            ->where('caduca_a', '<=', now())
            ->update(['estat' => ActionStatus::Caducada, 'data_fi' => now(), ...AgentWork::CLEARED]);

        $expiredChecks = AgentTask::query()
            ->where('estat', 'pendent')
            ->whereNull('recollit_a')
            ->whereNotNull('caduca_a')
            ->where('caduca_a', '<=', now())
            ->get();
        foreach ($expiredChecks as $feina) {
            $this->closeCheck($recorder, $feina, 'Cap instància no ha recollit el check a temps');
        }

        $expiredTests = $editorTests->expire();

        // Feines recollides que no han tornat resultat dins del seu temps (agent reiniciat, POST perdut).
        $lost = AgentWork::lost();
        foreach ($lost as $work) {
            match (true) {
                $work instanceof ActionRun => $work->update([
                    'estat' => ActionStatus::Caducada,
                    'sortida' => 'L\'agent ha recollit l\'acció però no n\'ha tornat el resultat',
                    'data_fi' => now(),
                    ...AgentWork::CLEARED,
                ]),
                $work instanceof AgentTask => $this->closeCheck($recorder, $work, 'L\'agent ha recollit el check però no n\'ha tornat el resultat'),
                default => $editorTests->lose($work),
            };
        }

        // Les avaries d'incidència l'acció de les quals acaba de caducar (actualització massiva).
        $incidents->reconcile();

        $this->line("Instàncies inactives: {$stale->count()}. Accions caducades: {$expired}. Checks caducats: {$expiredChecks->count()}. Proves caducades: {$expiredTests}. Feines perdudes: {$lost->count()}. Consoles inactives: {$idleConsoles}.");

        return self::SUCCESS;
    }

    /** Desa el check caducat com a "no disponible" i tanca la feina i el lot. */
    private function closeCheck(ResultRecorder $recorder, AgentTask $feina, string $message): void
    {
        $recorder->record(
            $feina->batch,
            $feina->check,
            $feina->student,
            new CheckResult(CheckStatus::Unavailable, $message),
            $feina->checkVersion,
        );
        $feina->update(['estat' => 'caducada', ...AgentWork::CLEARED]);
        $feina->batch->refreshTotals();
    }
}
