<?php

namespace Tests\Feature;

use App\Enums\ActionStatus;
use App\Enums\CheckStatus;
use App\Enums\DeploymentStatus;
use App\Enums\Executor;
use App\Enums\Role;
use App\Enums\TargetStatus;
use App\Filament\Resources\Actions\Pages\ManageActionRuns;
use App\Filament\Resources\Deployments\Pages\ListDeployments;
use App\Filament\Resources\Deployments\Pages\ManageDeploymentTargets;
use App\Jobs\RunAction;
use App\Models\Action;
use App\Models\ActionRun;
use App\Models\Check;
use App\Models\CheckRun;
use App\Models\Deployment;
use App\Models\DeploymentTarget;
use App\Models\Module;
use App\Models\Student;
use App\Models\User;
use App\Runner\DeploymentRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/** Desplegaments: aplicar una acció fins que tots els alumnes estiguin bé. */
class DeploymentTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Module $module;

    private User $teacher;

    private DeploymentRunner $runner;

    protected function setUp(): void
    {
        parent::setUp();

        // Fora de la franja de la nit, perquè els intents es llancin.
        Carbon::setTestNow('2026-12-01 10:00:00');
        Queue::fake();
        $this->module = Module::where('codi', '9991')->firstOrFail();
        $this->teacher = User::create(['nom' => 'Prof', 'email' => 'prof@example.com', 'password' => 'secret', 'rol' => Role::Teacher, 'es_actiu' => true]);
        $this->runner = app(DeploymentRunner::class);
    }

    private function action(array $checks = []): Action
    {
        $action = $this->module->actions()->create(['nom' => 'Instal·lar', 'executor' => Executor::Local]);
        $action->versions()->create(['versio' => 1, 'codi' => 'echo hola', 'temps_max_seg' => 60, 'checks_verificacio' => $checks ?: null]);

        return $action->fresh();
    }

    /** @return Collection<int, Student> */
    private function students(int $n = 2)
    {
        return $this->module->students()->orderBy('num_taula')->limit($n)->get();
    }

    /** Desa el resultat del darrer intent d'un alumne com si l'hagués acabat la cua. */
    private function finished(Deployment $deployment, Student $student, ActionStatus $status, string $output = ''): ActionRun
    {
        $target = $deployment->targets()->where('alumne_id', $student->id)->sole();

        return ActionRun::create([
            'execucio_id' => $target->darrer_lot_id, 'accio_id' => $deployment->accio_id,
            'versio_accio_id' => $deployment->action->currentVersion->id, 'alumne_id' => $student->id,
            'estat' => $status, 'sortida' => $output, 'data_inici' => now(), 'data_fi' => now(),
        ]);
    }

    private function target(Deployment $deployment, Student $student): DeploymentTarget
    {
        return $deployment->targets()->where('alumne_id', $student->id)->sole();
    }

    public function test_start_launches_the_first_attempt_for_every_student(): void
    {
        $action = $this->action();
        $students = $this->students();

        $deployment = $this->runner->start($action, $students, [], [], 60, now()->addDays(7), $this->teacher);

        $this->assertSame(DeploymentStatus::Running, $deployment->estat);
        $this->assertSame(1, $deployment->intents);
        $this->assertTrue($deployment->proper_intent_a->eq(now()->addHour()));
        $this->assertSame(2, $deployment->batches()->sole()->totals['expected']);
        $this->assertSame([TargetStatus::Running, TargetStatus::Running], $deployment->targets->pluck('estat')->all());
        Queue::assertPushed(RunAction::class, 2);
    }

    public function test_failing_students_are_retried_with_the_current_version_until_all_are_done(): void
    {
        $action = $this->action();
        [$a, $b] = $this->students()->all();
        $deployment = $this->runner->start($action, collect([$a, $b]), [], [], 60, null, $this->teacher);

        $this->finished($deployment, $a, ActionStatus::Changed);
        $this->finished($deployment, $b, ActionStatus::Unavailable, "L'equip no respon");
        $this->runner->tick($deployment);

        $this->assertSame(TargetStatus::Done, $this->target($deployment, $a)->estat);
        $this->assertSame(TargetStatus::Failing, $this->target($deployment, $b)->estat);
        $this->assertSame("unavailable: L'equip no respon", $this->target($deployment, $b)->missatge);
        Queue::assertPushed(RunAction::class, 2); // encara no toca

        // Mentrestant es corregeix el codi: el següent intent ja va amb la v2, i només per a qui falla.
        $action->versions()->create(['versio' => 2, 'codi' => 'echo adeu', 'temps_max_seg' => 60]);
        Carbon::setTestNow(now()->addMinutes(61));
        $this->runner->tick($deployment->refresh());

        Queue::assertPushed(RunAction::class, 3);
        Queue::assertPushed(RunAction::class, fn (RunAction $job) => $job->student->is($b) && $job->version->versio === 2);
        $this->assertSame(2, $this->target($deployment, $b)->intents);
        $this->assertSame(1, $this->target($deployment, $a)->intents);

        $this->finished($deployment->refresh(), $b, ActionStatus::Ok);
        $this->runner->tick($deployment);

        $deployment->refresh();
        $this->assertSame(DeploymentStatus::Completed, $deployment->estat);
        $this->assertSame(2, $this->target($deployment, $b)->okVersion->versio);
        $this->assertSame('2 / 2', $deployment->progressLabel());
        // Avís a la campaneta de qui l'ha creat.
        $this->assertSame(1, $this->teacher->notifications()->count());
        $this->assertStringContainsString('completat', $this->teacher->notifications()->first()->data['title']);
    }

    public function test_every_failure_is_retried_not_only_unreachable_equips(): void
    {
        $action = $this->action();
        $student = $this->students(1)->first();
        $deployment = $this->runner->start($action, collect([$student]), [], [], 30, null, $this->teacher);

        $this->finished($deployment, $student, ActionStatus::Error, 'Falta la variable ip_pve');
        Carbon::setTestNow(now()->addMinutes(31));
        $this->runner->tick($deployment);

        Queue::assertPushed(RunAction::class, 2);
        $this->assertSame(TargetStatus::Running, $this->target($deployment, $student)->estat);
    }

    public function test_an_action_with_verification_checks_is_done_only_when_they_pass(): void
    {
        $check = Check::whereHas('task.block', fn ($q) => $q->where('modul_id', $this->module->id))->firstOrFail();
        $action = $this->action([$check->id]);
        $student = $this->students(1)->first();
        $deployment = $this->runner->start($action, collect([$student]), [], [], 60, null, $this->teacher);

        $run = $this->finished($deployment, $student, ActionStatus::Ok);
        $this->runner->tick($deployment);
        $this->assertSame(TargetStatus::Running, $this->target($deployment, $student)->estat, 'espera els checks');

        $checkRun = CheckRun::create([
            'execucio_id' => $run->execucio_id, 'check_id' => $check->id, 'alumne_id' => $student->id,
            'estat' => CheckStatus::Fail, 'missatge' => 'nmap no hi és', 'data_execucio' => now(),
        ]);
        $this->runner->tick($deployment);
        $this->assertSame(TargetStatus::Failing, $this->target($deployment, $student)->estat);
        $this->assertStringContainsString('nmap no hi és', $this->target($deployment, $student)->missatge);

        $checkRun->update(['estat' => CheckStatus::Pass]);
        $this->target($deployment, $student)->update(['estat' => TargetStatus::Running]);
        $this->runner->tick($deployment);
        $this->assertSame(TargetStatus::Done, $this->target($deployment, $student)->estat);
        $this->assertSame(DeploymentStatus::Completed, $deployment->refresh()->estat);
    }

    public function test_the_limit_ends_it_and_excluded_students_do_not_count(): void
    {
        $action = $this->action();
        [$a, $b] = $this->students()->all();
        $deployment = $this->runner->start($action, collect([$a, $b]), [], [], 60, now()->addHours(2), $this->teacher);
        $this->finished($deployment, $a, ActionStatus::Ok);
        $this->finished($deployment, $b, ActionStatus::Failed);

        Carbon::setTestNow(now()->addHours(3));
        $this->runner->tick($deployment);
        $this->assertSame(DeploymentStatus::LimitReached, $deployment->refresh()->estat);
        $this->assertStringContainsString('límit', $this->teacher->notifications()->first()->data['title']);
        $this->runner->tick($deployment);
        Queue::assertPushed(RunAction::class, 2); // acabat: no es llança res més

        // Es reprèn i s'exclou qui falla: queda completat.
        $this->runner->resume($deployment, null);
        $this->target($deployment, $b)->update(['estat' => TargetStatus::Excluded]);
        $this->runner->tick($deployment->refresh());
        $this->assertSame(DeploymentStatus::Completed, $deployment->refresh()->estat);

        $this->expectException(InvalidArgumentException::class);
        $this->runner->resume($deployment, null);
    }

    public function test_stopped_deployments_and_the_night_launch_nothing(): void
    {
        $action = $this->action();
        $student = $this->students(1)->first();
        $deployment = $this->runner->start($action, collect([$student]), [], [], 60, null, $this->teacher);
        $this->finished($deployment, $student, ActionStatus::Failed);

        Carbon::setTestNow('2026-12-02 02:10:00');
        $this->assertTrue(DeploymentRunner::isQuietTime());
        $this->artisan('heimdeye:deployments')->assertSuccessful();
        Queue::assertPushed(RunAction::class, 1);

        Carbon::setTestNow('2026-12-02 03:30:00');
        $this->runner->stop($deployment, $this->teacher);
        $this->artisan('heimdeye:deployments')->assertSuccessful();
        Queue::assertPushed(RunAction::class, 1);
        $this->assertSame(DeploymentStatus::Stopped, $deployment->refresh()->estat);
    }

    public function test_an_action_that_cannot_be_launched_keeps_the_error_and_retries_later(): void
    {
        $action = $this->action();
        $student = $this->students(1)->first();
        $deployment = $this->runner->start($action, collect([$student]), [], [], 60, null, $this->teacher);
        $this->finished($deployment, $student, ActionStatus::Failed);

        // Una versió nova que no es pot desar així (ssh sense # hosts:) no s'arriba a executar.
        $action->update(['executor' => Executor::Ssh]);
        Carbon::setTestNow(now()->addMinutes(61));
        $this->runner->tick($deployment->refresh());

        $this->assertNotNull($deployment->refresh()->darrer_error);
        $this->assertSame(TargetStatus::Failing, $this->target($deployment, $student)->estat);
        $this->assertSame(DeploymentStatus::Running, $deployment->estat);
    }

    public function test_agent_work_waits_for_the_agent_and_expired_work_is_retried(): void
    {
        $action = $this->module->actions()->create(['nom' => 'nmap', 'executor' => Executor::Agent]);
        $action->versions()->create(['versio' => 1, 'codi' => "# hosts: web\napt-get install -y nmap", 'temps_max_seg' => 60]);
        $student = $this->students(1)->first();
        $deployment = $this->runner->start($action->fresh(), collect([$student]), [], [], 60, null, $this->teacher);

        $run = ActionRun::where('execucio_id', $this->target($deployment, $student)->darrer_lot_id)->sole();
        $this->assertSame(ActionStatus::Pendent, $run->estat);
        Carbon::setTestNow(now()->addMinutes(61));
        $this->runner->tick($deployment->refresh());
        $this->assertSame(TargetStatus::Running, $this->target($deployment, $student)->estat, 'l\'agent encara no l\'ha recollida');
        $this->assertSame(1, ActionRun::count());

        // Caduca (instància apagada): al següent intent es torna a encuar.
        $run->update(['estat' => ActionStatus::Caducada]);
        $this->runner->tick($deployment->refresh());
        $this->assertSame(TargetStatus::Failing, $this->target($deployment, $student)->estat);
        Carbon::setTestNow(now()->addMinutes(61));
        $this->runner->tick($deployment->refresh());
        $this->assertSame(2, ActionRun::where('estat', ActionStatus::Pendent)->count() + 1);
        $this->assertSame(2, $this->target($deployment, $student)->intents);
    }

    public function test_execute_with_the_checkbox_creates_a_deployment_and_the_screens_show_it(): void
    {
        $this->actingAs($this->teacher);
        $action = $this->action();
        $students = $this->students();

        Livewire::test(ManageActionRuns::class, ['record' => $action->id])
            ->callAction('executar', [
                'alumnes' => $students->map(fn ($s) => (string) $s->id)->all(),
                'desplegar' => true, 'cada' => 20, 'unitat' => 'min', 'fins_a' => null,
            ])
            ->assertHasNoActionErrors();

        $deployment = Deployment::sole();
        $this->assertSame(20, $deployment->cada_min);
        $this->assertNull($deployment->fins_a);
        $this->assertTrue($deployment->createdBy->is($this->teacher));
        Queue::assertPushed(RunAction::class, 2);

        Livewire::test(ListDeployments::class)->assertCanSeeTableRecords([$deployment])->assertSee('0 / 2');
        Livewire::test(ManageDeploymentTargets::class, ['record' => $deployment->id])
            ->assertCanSeeTableRecords($deployment->targets)
            ->assertSee('cada 20 min')
            ->callAction('aturar')
            ->assertHasNoActionErrors();
        $this->assertSame(DeploymentStatus::Stopped, $deployment->refresh()->estat);
    }

    public function test_execute_without_the_checkbox_runs_once_as_before(): void
    {
        $this->actingAs($this->teacher);
        $action = $this->action();
        $student = $this->students(1)->first();

        Livewire::test(ManageActionRuns::class, ['record' => $action->id])
            ->callAction('executar', ['alumnes' => [(string) $student->id]])
            ->assertHasNoActionErrors();

        $this->assertSame(0, Deployment::count());
        Queue::assertPushed(RunAction::class, 1);
    }
}
