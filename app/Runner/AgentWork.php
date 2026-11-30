<?php

namespace App\Runner;

use App\Enums\ActionStatus;
use App\Models\ActionRun;
use App\Models\AgentEditorTest;
use App\Models\AgentInstance;
use App\Models\AgentTask;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Feina que una instància d'agent ja ha recollit i encara no ha tornat (accions, checks, proves de
 * l'editor).
 *
 * L'agent executa una sola feina alhora i, mentre l'executa, no fa long poll: no envia batec. Per
 * això una instància amb una feina en curs dins del seu temps no es marca inactiva, i una feina
 * recollida que passa del seu temps màxim (més un marge) es dona per perduda: l'agent s'ha reiniciat
 * o no ha pogut enviar el resultat.
 */
class AgentWork
{
    /** Camps que es buiden quan una feina acaba: el codi, l'entorn amb els secrets i la màscara. */
    public const CLEARED = ['payload_agent' => null, 'mascara_agent' => null];

    /** Moment a partir del qual una feina recollida es dona per perduda. */
    public static function deadline(Model $work): ?CarbonInterface
    {
        if ($work->recollit_a === null) {
            return null;
        }
        $timeout = (int) ($work->payload_agent['timeout'] ?? 60);

        return $work->recollit_a->copy()->addSeconds(max($timeout, 1) + self::margin());
    }

    public static function margin(): int
    {
        return (int) config('heimdeye.agent.result_margin_seconds', 120);
    }

    /** Té la instància una feina recollida dins del seu temps? */
    public static function busy(AgentInstance $instance): bool
    {
        $now = now();

        return self::inFlight($instance->id)->contains(fn (Model $work) => ($deadline = self::deadline($work)) !== null && $deadline->greaterThan($now));
    }

    /**
     * Feines recollides que han passat del seu temps sense resultat.
     *
     * @return Collection<int, Model>
     */
    public static function lost(): Collection
    {
        $now = now();

        return self::inFlight()->filter(fn (Model $work) => ($deadline = self::deadline($work)) !== null && $deadline->lessThanOrEqualTo($now))->values();
    }

    /**
     * Feines recollides que esperen resultat, d'una instància o de totes.
     *
     * @return Collection<int, Model>
     */
    private static function inFlight(?int $instanceId = null): Collection
    {
        $scope = fn ($q) => $instanceId === null ? $q : $q->where('instancia_id', $instanceId);

        return collect()
            ->concat($scope(ActionRun::query()->where('estat', ActionStatus::Pendent)->whereNotNull('recollit_a'))->get())
            ->concat($scope(AgentTask::query()->where('estat', 'enviada')->whereNotNull('recollit_a'))->get())
            ->concat($scope(AgentEditorTest::query()->where('estat', 'enviada')->whereNotNull('recollit_a'))->get());
    }
}
