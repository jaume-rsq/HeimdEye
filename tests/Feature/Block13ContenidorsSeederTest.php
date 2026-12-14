<?php

namespace Tests\Feature;

use App\Enums\CheckKind;
use App\Enums\CheckStatus;
use App\Enums\Executor;
use App\Enums\Level;
use App\Models\Block;
use App\Models\Check;
use App\Models\Module;
use App\Models\Student;
use App\Runner\CheckRunner;
use App\Runner\CodeValidator;
use App\Runner\Params;
use Carbon\Carbon;
use Database\Seeders\Block13ContenidorsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class Block13ContenidorsSeederTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();

        // El tipus d'equip «docker» i la variable ip_docker es creen al panell (no al seeder);
        // el grup vm_mail el crea el seeder del bloc 12. Aquí els simulem perquè el validador
        // trobi els grups dels «# hosts:».
        $module = Module::where('codi', '9991')->sole();
        $module->variables()->updateOrCreate(['nivell' => Level::Module, 'clau' => 'ip_docker'], ['valor' => '10.{{x}}.0.22']);
        $module->hostTypes()->updateOrCreate(['nom' => 'docker'], [
            'grup_ansible' => 'vm_docker', 'es_unic' => false, 'nom_host' => 'docker{{ordre}}', 'adreca' => '{{ip_docker}}', 'posicio' => 90,
        ]);
        $module->hostTypes()->updateOrCreate(['nom' => 'mail'], [
            'grup_ansible' => 'vm_mail', 'es_unic' => false, 'nom_host' => 'mail{{ordre}}', 'adreca' => '10.{{x}}.0.25', 'posicio' => 91,
        ]);

        $this->seed(Block13ContenidorsSeeder::class);
    }

    public function test_block_13_has_its_eight_tasks_and_numbered_checks(): void
    {
        // Es pot tornar a executar sense duplicar res.
        $this->seed(Block13ContenidorsSeeder::class);
        $block = Block::where('numero', 13)->sole();

        $this->assertSame('Contenidors i WordPress', $block->titol);
        $this->assertSame(8, $block->tasks()->count());
        $checks = $this->checks();
        $this->assertCount(45, $checks);
        $this->assertSame(46, $checks->where('tipus', CheckKind::Required)->sum('punts'));
        $this->assertSame(4, $checks->where('tipus', CheckKind::Optional)->sum('punts'));
        $this->assertTrue($checks->every(fn (Check $c) => filled($c->descripcio) && filled($c->info) && $c->versions()->count() === 1));

        // Cada check porta el número <bloc>.<pas>.<n> del seu pas.
        foreach ($block->tasks as $task) {
            preg_match('/^Pas (\d+) /', $task->titol, $m);
            foreach ($task->checks as $check) {
                $this->assertMatchesRegularExpression('/^13\.'.$m[1].'\.\d+ /', $check->nom, $check->nom);
            }
        }
    }

    public function test_checks_are_active_from_14_december_to_11_january(): void
    {
        foreach ($this->checks() as $check) {
            $this->assertFalse($check->isActiveOn(Carbon::parse('2026-12-13')), $check->nom);
            $this->assertTrue($check->isActiveOn(Carbon::parse('2026-12-14')), $check->nom);
            $this->assertTrue($check->isActiveOn(Carbon::parse('2027-01-11')), $check->nom);
            $this->assertFalse($check->isActiveOn(Carbon::parse('2027-01-12')), $check->nom);
        }
    }

    public function test_the_code_passes_the_save_rules(): void
    {
        $validator = app(CodeValidator::class);
        $module = Block::where('numero', 13)->sole()->module;

        foreach ($this->checks() as $check) {
            $version = $check->currentVersion;
            $validator->validate($module, $check->executor, $version->codi);
            Params::values($version->parametres);
            $this->assertSyntax($version->codi, $check->nom);
        }
    }

    public function test_ssh_checks_target_the_docker_vm_except_the_mail_one(): void
    {
        $ssh = $this->checks()->filter(fn (Check $c) => $c->executor === Executor::Ssh);

        $this->assertGreaterThan(30, $ssh->count());
        foreach ($ssh as $check) {
            $group = str_starts_with($check->nom, '13.7.6 ') ? 'vm_mail' : 'vm_docker';
            $this->assertStringContainsString("# hosts: {$group}", $check->currentVersion->codi, $check->nom);
        }
    }

    public function test_no_check_changes_anything_or_writes_a_password(): void
    {
        foreach ($this->checks() as $check) {
            $code = $check->currentVersion->codi;
            // Res d'escriure: reiniciar, esborrar, crear contenidors o tocar WordPress.
            $this->assertDoesNotMatchRegularExpression('/systemctl\s+(restart|start|stop|reload)|\brm\s|docker\s+(rm|rmi|run|stop|kill|compose\s+(up|down|restart|rm))|\bapt(-get)?\s+install|\btee\s|update_option|wp_update_|wp_insert_|wp_delete_|->(update|insert|delete)\(/', $code, $check->nom);
            // (El 13.5.1 la busca a l'script de l'alumne, per això la nomena.)
            if (! str_starts_with($check->nom, '13.5.1 ')) {
                $this->assertStringNotContainsStringIgnoringCase('--password', $code, $check->nom);
            }
            // Cap check no ha de suposar el nom de l'administrador.
            $this->assertStringNotContainsString('admin_', $code, $check->nom);
        }
    }

    public function test_local_check_fails_with_a_message_when_the_vm_does_not_answer(): void
    {
        // Als alumnes de prova, el router i la VM són d'una xarxa de documentació que no respon.
        $check = $this->checks()->firstWhere('nom', '13.8.2 Des de l\'aula s\'arriba al web pel DNAT');

        $result = app(CheckRunner::class)->run($check, Student::where('usuari', 'alumne01')->sole());

        $this->assertSame(CheckStatus::Fail, $result->status);
        $this->assertStringContainsString('no respon', $result->message);
    }

    /** @return Collection<int, Check> */
    private function checks()
    {
        return Check::whereIn('tasca_id', Block::where('numero', 13)->sole()->tasks()->pluck('id'))->get();
    }

    private function assertSyntax(string $code, string $name): void
    {
        $process = new Process(['bash', '-n']);
        $process->setInput($code)->run();
        $this->assertTrue($process->isSuccessful(), "{$name}: {$process->getErrorOutput()}");
    }
}
