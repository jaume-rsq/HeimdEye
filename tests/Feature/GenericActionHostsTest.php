<?php

namespace Tests\Feature;

use App\Enums\Executor;
use App\Enums\Role;
use App\Filament\Actions\LaunchAction;
use App\Filament\Resources\Actions\Pages\ManageActionRuns;
use App\Jobs\RunAction;
use App\Models\Action;
use App\Models\ActionVersion;
use App\Models\Module;
use App\Models\User;
use App\Runner\ActionRunner;
use App\Runner\CodeValidator;
use App\Runner\ContextBuilder;
use App\Runner\HostsRewriter;
use App\Support\VariableResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/** Accions genèriques: "# hosts: triar_abans_executar" i els equips es trien en executar. */
class GenericActionHostsTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Module $module;

    protected function setUp(): void
    {
        parent::setUp();
        $this->module = Module::where('codi', '9991')->firstOrFail();
    }

    private function action(Executor $executor, string $code): Action
    {
        $action = $this->module->actions()->create(['nom' => 'Genèrica '.$executor->value, 'executor' => $executor]);
        $action->versions()->create(['versio' => 1, 'codi' => $code, 'temps_max_seg' => 60]);

        return $action->fresh();
    }

    public function test_the_code_is_rewritten_with_the_chosen_equips(): void
    {
        $ssh = "# hosts: triar_abans_executar\napt-get install -y nmap";
        $this->assertTrue(HostsRewriter::choosesAtLaunch(Executor::Ssh, $ssh));
        $this->assertSame("# hosts: pve:dns\napt-get install -y nmap", HostsRewriter::forLaunch(Executor::Ssh, $ssh, ['pve', 'dns']));
        $this->assertSame("# hosts: pve\ntrue", HostsRewriter::forLaunch(Executor::Ssh, "# hosts: pve\ntrue", ['dns']), 'si no tria, no es toca');

        $playbook = "- hosts: triar_abans_executar\n  tasks: []\n";
        $this->assertTrue(HostsRewriter::choosesAtLaunch(Executor::Ansible, $playbook));
        $this->assertSame("- hosts: dns\n  tasks: []\n", HostsRewriter::forLaunch(Executor::Ansible, $playbook, ['dns']));

        $this->expectException(InvalidArgumentException::class);
        HostsRewriter::forLaunch(Executor::Agent, "# hosts: triar_abans_executar\ntrue", []);
    }

    public function test_the_validator_accepts_it_alone(): void
    {
        $validator = app(CodeValidator::class);
        $this->assertNull($validator->hostTypes($this->module, Executor::Ssh, "# hosts: triar_abans_executar\ntrue"));
        $validator->validate($this->module, Executor::Ansible, "- hosts: triar_abans_executar\n  tasks: []\n");

        $this->expectException(InvalidArgumentException::class);
        $validator->hostTypes($this->module, Executor::Ssh, "# hosts: triar_abans_executar:pve\ntrue");
    }

    public function test_launching_needs_compatible_equips(): void
    {
        $runner = app(ActionRunner::class);
        $action = $this->action(Executor::Ssh, "# hosts: triar_abans_executar\ntrue");
        $runner->prepare($action, $action->currentVersion, ['pve', 'dns'], [], false);

        foreach ([[], ['dnswin']] as $types) {
            try {
                $runner->prepare($action, $action->currentVersion, $types, [], false);
                $this->fail('Hauria de refusar '.json_encode($types));
            } catch (InvalidArgumentException $e) {
                $this->assertMatchesRegularExpression('/Cal triar|SSH/', $e->getMessage());
            }
        }
    }

    public function test_the_picker_shows_only_compatible_equips_and_is_required(): void
    {
        $rows = function (Action $action) {
            $field = collect(LaunchAction::schema($action, [], $action->currentVersion->codi))
                ->first(fn ($c) => method_exists($c, 'getName') && $c->getName() === 'equips' && ! $c->isHidden());

            return [array_keys($field->getRows()), $field->isRequired()];
        };

        [$ssh, $required] = $rows($this->action(Executor::Ssh, "# hosts: triar_abans_executar\ntrue"));
        $this->assertTrue($required);
        $this->assertContains('pve', $ssh);
        $this->assertNotContains('dnswin', $ssh);
        $this->assertNotContains('estacio', $ssh);

        [$ansible] = $rows($this->action(Executor::Ansible, "- hosts: triar_abans_executar\n  tasks: []\n"));
        $this->assertContains('dnswin', $ansible);
        $this->assertContains('pve', $ansible);
    }

    public function test_the_job_runs_the_code_on_the_chosen_equips(): void
    {
        Queue::fake();
        $teacher = User::create(['nom' => 'Prof', 'email' => 'prof@example.com', 'password' => 'secret', 'rol' => Role::Teacher, 'es_actiu' => true]);
        $action = $this->action(Executor::Ansible, "- hosts: triar_abans_executar\n  gather_facts: false\n  tasks:\n    - ansible.builtin.ping:\n");
        $student = $this->module->students()->orderBy('ordre')->firstOrFail();

        Livewire::actingAs($teacher)->test(ManageActionRuns::class, ['record' => $action->id])
            ->callAction('executar', ['alumnes' => [(string) $student->id], 'equips' => ['dns']])
            ->assertHasNoActionErrors();
        Queue::assertPushed(RunAction::class, fn (RunAction $job) => $job->hostTypes === ['dns']);

        $context = (new ContextBuilder(app(VariableResolver::class)))
            ->build($this->module, $student, Executor::Ansible, $action->currentVersion->codi, 60, [], false, ['dns']);
        $this->assertStringContainsString('- hosts: dns', $context->code);

        // Un check (sense equips triats) no s'executa: dona error.
        $this->expectException(InvalidArgumentException::class);
        (new ContextBuilder(app(VariableResolver::class)))
            ->build($this->module, $student, Executor::Ansible, (new ActionVersion(['codi' => $action->currentVersion->codi]))->codi, 60);
    }
}
