<?php

namespace Tests\Feature;

use App\Enums\Executor;
use App\Models\Action;
use App\Runner\Ansible\Playbook;
use App\Runner\CodeValidator;
use App\Runner\HostsRewriter;
use App\Runner\Params;
use App\Support\Library;
use Database\Seeders\LibraryCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class LibraryCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LibraryCatalogSeeder::class);
    }

    public function test_actions_are_in_the_library_module(): void
    {
        $library = Library::module();
        $this->assertNotNull($library);

        $actions = Action::where('modul_id', $library->id)->get();
        $this->assertCount(18, $actions);
        $this->assertTrue($actions->every(fn (Action $a) => $a->executor === Executor::Ansible && filled($a->descripcio)));
        $this->assertSame(
            ['Linux' => 7, 'Proxmox' => 3, 'Windows' => 8],
            $actions->groupBy(fn (Action $a) => $a->block->titol)->map->count()->sortKeys()->all(),
        );
        $this->assertSame(18, $actions->pluck('nom')->unique()->count());
        $this->assertSame(
            ['Linux' => ['linux'], 'Proxmox' => ['linux'], 'Windows' => ['windows']],
            $actions->groupBy(fn (Action $a) => $a->block->titol)->map(fn ($g) => $g->pluck('sistema.value')->unique()->values()->all())->sortKeys()->all(),
        );
    }

    public function test_seeding_twice_changes_nothing(): void
    {
        $this->seed(LibraryCatalogSeeder::class);

        $this->assertSame(18, Action::where('modul_id', Library::module()->id)->count());
        $this->assertTrue(Action::where('modul_id', Library::module()->id)->get()->every(fn (Action $a) => $a->versions()->count() === 1));
    }

    public function test_every_play_goes_to_the_marker_and_can_be_rewritten(): void
    {
        foreach ($this->actions() as $action) {
            $code = $action->currentVersion->codi;
            $this->assertSame([HostsRewriter::CHOOSE], Playbook::parse($code)->hostGroups(), $action->nom);
            $this->assertTrue(HostsRewriter::choosesAtLaunch(Executor::Ansible, $code), $action->nom);

            $rewritten = HostsRewriter::forLaunch(Executor::Ansible, $code, ['estacio_windows']);
            $this->assertSame(['estacio_windows'], Playbook::parse($rewritten)->hostGroups(), $action->nom);
        }
    }

    public function test_code_passes_the_save_rules_and_params_are_valid(): void
    {
        $validator = app(CodeValidator::class);
        $library = Library::module();

        foreach ($this->actions() as $action) {
            $version = $action->currentVersion;
            $validator->validate($library, $action->executor, $version->codi);
            $validator->assertNoLeakedSecrets($library, $action->executor, $version->codi);

            $this->assertLessThanOrEqual(3600, $version->temps_max_seg, $action->nom);
            $values = Params::values($version->parametres);
            foreach ($version->parametres as $param) {
                $this->assertMatchesRegularExpression(Params::NAME_RULE, $param['name'], $action->nom);
            }
            // Tots els paràmetres que el codi fa servir han d'estar declarats.
            preg_match_all('/\{\{\s*([A-Z][A-Z0-9_]+)\b/', $version->codi, $used);
            $this->assertSame([], array_diff(array_unique($used[1]), array_keys($values)), $action->nom);
        }
    }

    public function test_ansible_syntax_is_valid(): void
    {
        $probe = new Process(['ansible-playbook', '--version']);
        $probe->run();
        if (! $probe->isSuccessful()) {
            $this->markTestSkipped('ansible-playbook no és instal·lat');
        }

        foreach ($this->actions() as $action) {
            $version = $action->currentVersion;
            $dir = sys_get_temp_dir().'/he-'.uniqid();
            mkdir($dir);
            file_put_contents("{$dir}/inventari.ini", "[estacio_windows]\nprova ansible_host=192.0.2.1\n");
            file_put_contents("{$dir}/play.yml", HostsRewriter::forLaunch(Executor::Ansible, $version->codi, ['estacio_windows']));
            file_put_contents("{$dir}/params.json", json_encode((object) Params::values($version->parametres)));

            $process = new Process(['ansible-playbook', '-i', "{$dir}/inventari.ini", '-e', "@{$dir}/params.json", '--syntax-check', "{$dir}/play.yml"]);
            $process->run();
            $this->assertTrue($process->isSuccessful(), "{$action->nom}: {$process->getErrorOutput()}{$process->getOutput()}");
        }
    }

    /** @return Collection<int, Action> */
    private function actions()
    {
        return Action::where('modul_id', Library::module()->id)->with('currentVersion')->get();
    }
}
