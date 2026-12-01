<?php

namespace App\Runner;

use App\Enums\CheckStatus;
use App\Enums\DeploymentStatus;
use App\Enums\TargetStatus;
use App\Filament\Resources\Deployments\DeploymentResource;
use App\Models\Action;
use App\Models\ActionRun;
use App\Models\Check;
use App\Models\CheckRun;
use App\Models\Deployment;
use App\Models\DeploymentTarget;
use App\Models\Module;
use App\Models\Student;
use App\Models\User;
use Filament\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Desplegaments: aplica una acció als alumnes triats fins que tots estiguin bé.
 *
 * Cada minut (heimdeye:deployments) es mira el resultat del darrer intent de cada alumne i, quan
 * toca, es torna a llançar l'acció als que encara no estan bé, sempre amb la versió vigent: si es
 * corregeix el codi, el següent intent ja va amb la correcció. Un alumne està bé quan totes les
 * execucions del seu darrer intent són ok o changed i, si l'acció té checks de verificació, quan
 * aquests també passen. El desplegament s'acaba quan tots estan bé (o exclosos), quan arriba el
 * límit o quan el professor l'atura. Un desplegament acabat no es reobre.
 */
class DeploymentRunner
{
    /** Sense cap resultat al cap d'aquest temps, l'intent es dona per fallat. */
    private const STALE_HOURS = 6;

    public function __construct(private ActionRunner $actions) {}

    /**
     * Crea el desplegament i en llança el primer intent.
     *
     * @param  Collection<int, Student>  $students
     * @param  list<string>  $hostTypes
     * @param  array<string, string>  $params
     *
     * @throws InvalidArgumentException si l'acció no es pot executar així
     */
    public function start(Action $action, Collection $students, array $hostTypes, array $params, int $everyMinutes, ?Carbon $until, ?User $user, ?Module $context = null): Deployment
    {
        if ($students->isEmpty()) {
            throw new InvalidArgumentException('Cal triar algun alumne');
        }
        if ($everyMinutes < 5) {
            throw new InvalidArgumentException('L\'interval mínim és de 5 minuts');
        }
        if ($until !== null && $until->isPast()) {
            throw new InvalidArgumentException('El límit ha de ser una data futura');
        }
        $version = $action->currentVersion ?? throw new InvalidArgumentException("L'acció no té codi");
        $module = ActionRunner::contextModule($action, $context);
        $this->actions->prepare($action, $version, $hostTypes, $params, false, $module);

        $deployment = DB::transaction(function () use ($action, $module, $students, $hostTypes, $params, $everyMinutes, $until, $user) {
            $deployment = Deployment::create([
                'accio_id' => $action->id,
                'modul_id' => $module->id === $action->modul_id ? null : $module->id,
                'parametres' => $params ?: null,
                'tipus_equip' => $hostTypes ?: null,
                'cada_min' => $everyMinutes,
                'fins_a' => $until,
                'estat' => DeploymentStatus::Running,
                'proper_intent_a' => now(),
                'creat_per' => $user?->id,
            ]);
            foreach ($students as $student) {
                $deployment->targets()->create(['alumne_id' => $student->id, 'estat' => TargetStatus::Pending]);
            }

            return $deployment;
        });

        $this->tick($deployment, force: true);

        return $deployment->refresh();
    }

    /**
     * Un pas del desplegament: actualitza l'estat dels alumnes amb el resultat dels seus intents,
     * el tanca si ja ha acabat i, si toca, llança un intent nou. Amb $force, l'intent es llança
     * ara encara que no toqui (botó «Intentar ara» i primer intent).
     */
    public function tick(Deployment $deployment, bool $force = false): void
    {
        if ($deployment->estat->isFinished()) {
            return;
        }
        $deployment->loadMissing('action.currentVersion', 'action.module', 'contextModule');
        $targets = $deployment->targets()->with('student')->get();

        foreach ($targets->where('estat', TargetStatus::Running) as $target) {
            $this->evaluate($deployment, $target);
        }

        if ($targets->every(fn (DeploymentTarget $t) => $t->estat->isSettled())) {
            $this->finish($deployment, DeploymentStatus::Completed);

            return;
        }
        if ($deployment->fins_a?->isPast()) {
            // S'esperen els intents en marxa: el seu resultat compta.
            if ($targets->doesntContain('estat', TargetStatus::Running)) {
                $this->finish($deployment, DeploymentStatus::LimitReached);
            }

            return;
        }

        $due = $force || ($deployment->proper_intent_a !== null && $deployment->proper_intent_a->lte(now()) && ! self::isQuietTime());
        if ($due) {
            $this->attempt($deployment, $targets->whereIn('estat', [TargetStatus::Pending, TargetStatus::Failing]));
        }
    }

    /** Atura el desplegament (el professor): no es llança res més. Els intents en marxa acaben. */
    public function stop(Deployment $deployment, ?User $user): void
    {
        $deployment->update([
            'estat' => DeploymentStatus::Stopped,
            'aturat_per' => $user?->id,
            'acabat_a' => now(),
            'proper_intent_a' => null,
        ]);
    }

    /** Reprèn un desplegament aturat o que ha arribat al límit, amb un límit nou. */
    public function resume(Deployment $deployment, ?Carbon $until): void
    {
        if ($deployment->estat === DeploymentStatus::Completed) {
            throw new InvalidArgumentException('Un desplegament completat no es reprèn: llança\'n un de nou si cal');
        }
        if ($until !== null && $until->isPast()) {
            throw new InvalidArgumentException('El límit ha de ser una data futura');
        }
        $deployment->update([
            'estat' => DeploymentStatus::Running,
            'fins_a' => $until,
            'aturat_per' => null,
            'acabat_a' => null,
            'proper_intent_a' => now(),
        ]);
    }

    /**
     * Si ara som a la franja de la nit en què no es llancen intents: els checks nocturns i el
     * desplegament de l'aplicació esperen que la cua estigui buida.
     */
    public static function isQuietTime(?Carbon $at = null): bool
    {
        $at ??= now();
        [$h, $m] = array_map('intval', explode(':', (string) config('heimdeye.runner.nightly_at', '02:00')));
        $nightly = $at->copy()->setTime($h, $m);
        foreach ([$nightly->copy()->subDay(), $nightly, $nightly->copy()->addDay()] as $n) {
            $from = $n->copy()->subMinutes((int) config('heimdeye.runner.deployments_quiet_before', 20));
            $to = $n->copy()->addMinutes((int) config('heimdeye.runner.deployments_quiet_after', 60));
            if ($at->between($from, $to)) {
                return true;
            }
        }

        return false;
    }

    /** @param  Collection<int, DeploymentTarget>  $targets */
    private function attempt(Deployment $deployment, Collection $targets): void
    {
        $deployment->update(['proper_intent_a' => now()->addMinutes($deployment->cada_min)]);
        if ($targets->isEmpty()) {
            return; // tots bé o en marxa: es mira al proper pas
        }
        $deployment->update(['intents' => $deployment->intents + 1]);

        $action = $deployment->action;
        $students = $targets->map(fn (DeploymentTarget $t) => $t->student)->values();
        try {
            $batch = $this->actions->prepareBatch($action, $students, $deployment->tipus_equip ?? [], $deployment->parametres ?? [], $deployment->createdBy, false, $deployment->contextModule);
            $batch->update(['desplegament_id' => $deployment->id]);
            foreach ($targets as $target) {
                $target->update([
                    'estat' => TargetStatus::Running,
                    'intents' => $target->intents + 1,
                    'darrer_lot_id' => $batch->id,
                ]);
            }
            $deployment->update(['darrer_error' => null]);
            $this->actions->dispatchBatch($batch, $action, $students, $deployment->tipus_equip ?? [], $deployment->parametres ?? [], $deployment->createdBy);
        } catch (InvalidArgumentException $e) {
            // L'acció ara no es pot llançar (codi, paràmetres, equips...): es torna a provar al
            // proper intent, potser ja amb una versió corregida.
            $deployment->update(['darrer_error' => $e->getMessage()]);
        }
    }

    /** Mira el resultat del darrer intent d'un alumne. */
    private function evaluate(Deployment $deployment, DeploymentTarget $target): void
    {
        $batch = $target->lastBatch;
        if ($batch === null) {
            $target->update(['estat' => TargetStatus::Failing, 'missatge' => 'L\'intent no té lot d\'execucions']);

            return;
        }
        $runs = ActionRun::where('execucio_id', $batch->id)->where('alumne_id', $target->alumne_id)->get();
        $stale = $batch->data_inici?->lt(now()->subHours(self::STALE_HOURS)) ?? false;

        if ($runs->isEmpty() || $runs->contains(fn (ActionRun $r) => $r->estat->isPending())) {
            if ($stale) {
                $target->update(['estat' => TargetStatus::Failing, 'missatge' => 'L\'intent no ha donat resultat']);
            }

            return;
        }

        $failed = $runs->first(fn (ActionRun $r) => $r->estat->isFailure());
        if ($failed !== null) {
            $target->update(['estat' => TargetStatus::Failing, 'missatge' => self::message($failed)]);

            return;
        }

        $run = $runs->sortBy('data_inici')->first();
        [$verified, $message] = $this->verification($deployment, $run, $stale);
        if ($verified === null) {
            return; // els checks encara no han donat resultat
        }
        $target->update($verified
            ? ['estat' => TargetStatus::Done, 'versio_ok_id' => $run->versio_accio_id, 'be_des_de' => now(), 'missatge' => $message]
            : ['estat' => TargetStatus::Failing, 'missatge' => $message]);
    }

    /**
     * Els checks de verificació de la versió que s'ha executat, per a l'alumne, després de l'acció.
     *
     * @return array{0: ?bool, 1: string} [bé, missatge]; bé = null si encara s'esperen resultats
     */
    private function verification(Deployment $deployment, ActionRun $run, bool $stale): array
    {
        $ids = $run->version?->checks_verificacio ?? [];
        if ($ids === []) {
            return [true, $run->estat->value];
        }

        $results = CheckRun::with('check')
            ->whereIn('check_id', $ids)
            ->where('alumne_id', $run->alumne_id)
            ->where('data_execucio', '>=', $run->data_inici)
            ->orderByDesc('data_execucio')
            ->get()
            ->unique('check_id');
        $existing = Check::whereIn('id', $ids)->count();

        if ($results->count() < $existing) {
            return $stale ? [false, 'Els checks de verificació no han donat resultat'] : [null, ''];
        }
        $bad = $results->first(fn (CheckRun $r) => ! in_array($r->estat, [CheckStatus::Pass, CheckStatus::Skipped], true));
        if ($bad !== null) {
            return [false, Str::limit("No passa el check «{$bad->check?->nom}»: ".($bad->missatge ?? $bad->estat->value), 250)];
        }

        return [true, 'L\'acció i els checks de verificació són correctes'];
    }

    private function finish(Deployment $deployment, DeploymentStatus $status): void
    {
        $deployment->update(['estat' => $status, 'acabat_a' => now(), 'proper_intent_a' => null]);
        $this->notify($deployment);
    }

    /** Avís a la campaneta del panell de qui ha creat el desplegament. */
    private function notify(Deployment $deployment): void
    {
        $user = $deployment->createdBy;
        if ($user === null) {
            return;
        }
        $completed = $deployment->estat === DeploymentStatus::Completed;
        $pending = $deployment->targets()->whereNotIn('estat', [TargetStatus::Done, TargetStatus::Excluded])->count();

        // Ara mateix, no per la cua: la cua pot anar plena d'intents i checks.
        $user->notifyNow(Notification::make()
            ->title(($completed ? 'Desplegament completat: ' : 'Desplegament al límit: ').$deployment->action->nom)
            ->body($completed
                ? "Tots els alumnes estan bé ({$deployment->progressLabel()})."
                : "{$pending} alumnes encara no estan bé ({$deployment->progressLabel()}).")
            ->status($completed ? 'success' : 'warning')
            ->actions([
                NotificationAction::make('veure')
                    ->label('Veure')
                    ->url(DeploymentResource::getUrl('view', ['record' => $deployment], panel: 'admin')),
            ])
            ->toDatabase());
    }

    /** Primera línia útil de la sortida d'una execució fallada. */
    private static function message(ActionRun $run): string
    {
        $line = Str::of((string) $run->sortida)->trim()->explode("\n")->map(fn ($l) => trim($l))->first(fn ($l) => $l !== '') ?? '';

        return Str::limit($run->estat->value.($line !== '' ? ": {$line}" : ''), 250);
    }
}
