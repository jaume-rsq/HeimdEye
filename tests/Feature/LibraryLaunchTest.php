<?php

namespace Tests\Feature;

use App\Enums\CheckKind;
use App\Enums\CheckStatus;
use App\Enums\Executor;
use App\Enums\HostSystem;
use App\Enums\Role;
use App\Filament\Actions\LaunchAction;
use App\Filament\Resources\Actions\Pages\ManageActionRuns;
use App\Jobs\RunAction;
use App\Jobs\RunCheck;
use App\Models\Action;
use App\Models\CheckStudent;
use App\Models\Module;
use App\Models\RunBatch;
use App\Models\User;
use App\Runner\ActionRunner;
use App\Runner\CheckResult;
use App\Runner\CheckRunner;
use App\Runner\DeploymentRunner;
use App\Runner\ResultRecorder;
use App\Support\ActionSummary;
use App\Support\Library;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/** Les accions de la biblioteca es llancen en un mòdul de context, sense copiar-les. */
class LibraryLaunchTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Module $library;

    private Module $module;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = Library::ensure();
        $this->module = Module::where('codi', '9991')->firstOrFail();
    }

    private function action(string $code, Executor $executor = Executor::Ansible): Action
    {
        $action = $this->library->actions()->create(['nom' => 'Biblioteca '.md5($code), 'executor' => $executor]);
        $action->versions()->create(['versio' => 1, 'codi' => $code, 'temps_max_seg' => 60]);

        return $action->fresh();
    }

    public function test_a_library_action_needs_a_context_module_and_its_batch_belongs_to_it(): void
    {
        Queue::fake();
        $action = $this->action("- hosts: triar_abans_executar\n  gather_facts: false\n  tasks:\n    - ansible.builtin.ping:\n");
        $students = $this->module->students()->orderBy('ordre')->take(2)->get();
        $runner = app(ActionRunner::class);

        try {
            $runner->launch($action, $students, ['dns']);
            $this->fail('Sense mòdul de context no es pot llançar');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('mòdul', $e->getMessage());
        }

        $batch = $runner->launch($action, $students, ['dns'], context: $this->module);
        $this->assertSame($this->module->id, $batch->modul_id);
        Queue::assertPushed(RunAction::class, 2);
        Queue::assertPushed(RunAction::class, fn (RunAction $job) => $job->batch->modul_id === $this->module->id && $job->hostTypes === ['dns']);

        // Una acció d'un mòdul no es pot llançar en un altre.
        $own = $this->module->actions()->create(['nom' => 'Pròpia', 'executor' => Executor::Ansible]);
        $own->versions()->create(['versio' => 1, 'codi' => "- hosts: dns\n  tasks: []\n", 'temps_max_seg' => 60]);
        $this->expectException(InvalidArgumentException::class);
        $runner->launch($own->fresh(), $students, [], context: Library::ensure());
    }

    public function test_the_chosen_equips_replace_the_hosts_of_a_library_action(): void
    {
        $action = $this->action("- hosts: pve\n  tasks: []\n");

        $this->assertSame("- hosts: dns\n  tasks: []\n", ActionRunner::launchCode($action, $action->currentVersion->codi, ['dns']));
        $this->assertSame("- hosts: pve\n  tasks: []\n", ActionRunner::launchCode($action, $action->currentVersion->codi, []));
        app(ActionRunner::class)->prepare($action, $action->currentVersion, ['dnswin'], [], false, $this->module);

        // Fora de la biblioteca, el codi no canvia: els equips triats només en filtren.
        $own = $this->module->actions()->create(['nom' => 'Pròpia', 'executor' => Executor::Ansible]);
        $this->assertSame("- hosts: pve\n  tasks: []\n", ActionRunner::launchCode($own, "- hosts: pve\n  tasks: []\n", ['dns']));
    }

    public function test_a_deployment_of_a_library_action_runs_in_its_module(): void
    {
        Queue::fake();
        $action = $this->action("- hosts: triar_abans_executar\n  gather_facts: false\n  tasks:\n    - ansible.builtin.ping:\n");
        $students = $this->module->students()->orderBy('ordre')->take(2)->get();

        $deployment = app(DeploymentRunner::class)->start($action, $students, ['dns'], [], 60, null, null, $this->module);

        $this->assertSame($this->module->id, $deployment->modul_id);
        $this->assertSame($this->module->id, RunBatch::where('desplegament_id', $deployment->id)->sole()->modul_id);
        Queue::assertPushed(RunAction::class, 2);
    }

    public function test_the_form_lets_choose_the_module_its_students_and_equips(): void
    {
        Queue::fake();
        $teacher = User::create(['nom' => 'Prof', 'email' => 'prof@example.com', 'password' => 'secret', 'rol' => Role::Teacher, 'es_actiu' => true, 'es_admin' => true]);
        $action = $this->action("- hosts: triar_abans_executar\n  gather_facts: false\n  tasks:\n    - ansible.builtin.ping:\n");
        $student = $this->module->students()->orderBy('ordre')->firstOrFail();

        $this->assertNotContains('estacio', array_keys(LaunchAction::compatibleHostTypes($this->module, Executor::Ssh)->keyBy('nom')->all()));
        $this->assertContains('estacio', array_keys(LaunchAction::compatibleHostTypes($this->module, Executor::Ansible)->keyBy('nom')->all()));

        Livewire::actingAs($teacher)->test(ManageActionRuns::class, ['record' => $action->id])
            ->callAction('executar', ['context' => (string) $this->module->id, 'alumnes' => [(string) $student->id], 'equips' => ['dns']])
            ->assertHasNoActionErrors();
        Queue::assertPushed(RunAction::class, fn (RunAction $job) => $job->batch->modul_id === $this->module->id && $job->student->is($student));
    }

    public function test_the_status_grid_lists_the_students_that_got_it(): void
    {
        $action = $this->action("- hosts: dns\n  tasks: []\n");
        $student = $this->module->students()->orderBy('ordre')->firstOrFail();
        $this->assertSame([], ActionSummary::students($action));

        $batch = RunBatch::create(['modul_id' => $this->module->id, 'origen' => 'accio', 'data_inici' => now()]);
        $action->runs()->create(['execucio_id' => $batch->id, 'versio_accio_id' => $action->currentVersion->id, 'alumne_id' => $student->id, 'estat' => 'ok', 'data_inici' => now()]);

        $this->assertSame([$student->id], array_column(ActionSummary::students($action), 'id'));
    }

    public function test_a_library_check_only_informs(): void
    {
        $task = $this->library->blocks()->firstOrFail()->tasks()->firstOrFail();
        $check = $task->checks()->create(['nom' => 'Info', 'executor' => Executor::Ansible, 'tipus' => CheckKind::Optional, 'punts' => 0]);
        $student = $this->module->students()->orderBy('ordre')->firstOrFail();
        $batch = RunBatch::create(['modul_id' => $this->module->id, 'origen' => 'manual', 'data_inici' => now()]);

        $run = app(ResultRecorder::class)->record($batch, $check, $student, new CheckResult(CheckStatus::Pass, 'ok'));

        $this->assertTrue($run->exists);
        $this->assertFalse(CheckStudent::where('check_id', $check->id)->exists());
    }

    public function test_a_library_check_is_launched_in_a_module_with_other_equips(): void
    {
        Queue::fake();
        $task = $this->library->blocks()->firstOrFail()->tasks()->firstOrFail();
        $check = $task->checks()->create(['nom' => 'Ping', 'executor' => Executor::Ansible, 'tipus' => CheckKind::Optional, 'punts' => 0]);
        $check->versions()->create(['versio' => 1, 'codi' => "- hosts: pve\n  gather_facts: false\n  tasks:\n    - ansible.builtin.ping:\n", 'temps_max_seg' => 30]);
        $check = $check->fresh();
        $students = $this->module->students()->orderBy('ordre')->take(2)->get();

        $batch = app(CheckRunner::class)->launch($check, $students, context: $this->module, hostTypes: ['dns']);

        $this->assertSame($this->module->id, $batch->modul_id);
        Queue::assertPushed(RunCheck::class, fn (RunCheck $job) => $job->hostTypes === ['dns']);
        $this->assertStringContainsString('- hosts: dns', CheckRunner::withHosts($check, $check->currentVersion, ['dns'])->codi);
        $this->assertStringContainsString('- hosts: pve', $check->currentVersion->fresh()->codi, 'la versió desada no canvia');

        // Un check d'un mòdul no admet ni un altre mòdul ni altres equips.
        $own = $this->module->blocks()->firstOrFail()->tasks()->firstOrFail()->checks()->firstOrFail();
        $this->expectException(InvalidArgumentException::class);
        app(CheckRunner::class)->launch($own, $students, hostTypes: ['dns']);
    }

    public function test_only_equips_of_the_same_system_are_offered_and_accepted(): void
    {
        $action = $this->action("- hosts: triar_abans_executar\n  tasks: []\n");
        $action->update(['sistema' => HostSystem::Windows]);
        $action = $action->fresh();

        $offered = LaunchAction::compatibleHostTypes($this->module, Executor::Ansible, $action->sistema)->pluck('nom')->all();
        $this->assertContains('estacio', $offered);
        $this->assertContains('dnswin', $offered);
        $this->assertNotContains('pve', $offered);
        $this->assertContains('router', $offered, 'un tipus sense sistema surt sempre');

        app(ActionRunner::class)->prepare($action, $action->currentVersion, ['estacio'], [], false, $this->module);
        $this->expectExceptionMessage('Windows');
        app(ActionRunner::class)->prepare($action, $action->currentVersion, ['pve'], [], false, $this->module);
    }
}
