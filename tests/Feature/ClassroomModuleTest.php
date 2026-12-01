<?php

namespace Tests\Feature;

use App\Enums\Executor;
use App\Enums\MemberRole;
use App\Enums\ModuleKind;
use App\Enums\Role;
use App\Filament\Resources\Students\StudentResource;
use App\Jobs\RunAction;
use App\Models\Module;
use App\Models\Student;
use App\Models\User;
use App\Runner\ActionRunner;
use App\Support\Library;
use App\Support\StudentImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

/** Mòduls d'aula: al curs Biblioteca, els seus «alumnes» són els equips d'una aula. */
class ClassroomModuleTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Module $library;

    private Module $classroom;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = Library::ensure();
        $this->classroom = Module::create([
            'curs_id' => $this->library->curs_id,
            'cicle_id' => $this->library->cicle_id,
            'codi' => 'A21',
            'nom' => 'Aula 21',
            'tipus' => ModuleKind::Classroom,
        ]);
    }

    private function import(string $csv): array
    {
        $importer = app(StudentImporter::class);

        return $importer->apply($this->classroom, $importer->parse($csv, true), false);
    }

    public function test_a_classroom_module_is_not_the_library_and_can_be_a_launch_context(): void
    {
        $this->assertTrue($this->library->isLibrary());
        $this->assertFalse($this->classroom->isLibrary());
        $this->assertTrue($this->classroom->isClassroom());

        $regular = Module::regular()->pluck('id');
        $this->assertContains($this->classroom->id, $regular);
        $this->assertNotContains($this->library->id, $regular);
        $this->assertArrayHasKey($this->classroom->id, Library::targetModules());
        $this->assertArrayNotHasKey($this->library->id, Library::targetModules());
    }

    public function test_equips_are_imported_without_user_and_keep_their_variables(): void
    {
        $users = User::count();
        $result = $this->import("equip,ip,mac\nPC07,192.168.21.7,aa:bb:cc:dd:ee:07\nPC12,192.168.21.12,aa:bb:cc:dd:ee:12\n");

        $this->assertSame(2, $result['nous']);
        $this->assertSame($users, User::count(), 'un equip no té usuari d\'accés');
        $pc = $this->classroom->students()->where('usuari', 'pc07')->sole();
        $this->assertNull($pc->usuari_id);
        $this->assertSame('PC07', $pc->nom_complet);
        $this->assertSame(7, $pc->ordre);
        $this->assertSame(MemberRole::Student, $pc->rol);
        $this->assertSame(['ip' => '192.168.21.7', 'mac' => 'aa:bb:cc:dd:ee:07'], $pc->variables);

        // Tornar a importar la mateixa llista no canvia res; una MAC nova és un canvi.
        $importer = app(StudentImporter::class);
        $plan = $importer->plan($this->classroom, $importer->parse("equip,ip,mac\nPC07,192.168.21.7,aa:bb:cc:dd:ee:07\nPC12,192.168.21.12,ff:ff:ff:ff:ff:12\n", true));
        $this->assertSame(1, $plan['iguals']);
        $this->assertSame(['mac' => ['aa:bb:cc:dd:ee:12', 'ff:ff:ff:ff:ff:12']], $plan['canvis'][0]['diferencies']);

        $this->expectException(InvalidArgumentException::class);
        $importer->parse("alumne,email\nPC01,pc01@example.com\n", true);
    }

    public function test_a_library_action_runs_on_the_equips_of_a_classroom(): void
    {
        Queue::fake();
        $this->import("equip,ip\nPC01,192.168.21.1\nPC02,192.168.21.2\n");
        $this->classroom->hostTypes()->create(['nom' => 'pc', 'grup_ansible' => 'pc', 'nom_host' => '{{ usuari }}', 'adreca' => '{{ ip }}', 'sistema' => 'windows']);
        $action = $this->library->actions()->create(['nom' => 'Ping', 'executor' => Executor::Ansible]);
        $action->versions()->create(['versio' => 1, 'codi' => "- hosts: triar_abans_executar\n  gather_facts: false\n  tasks:\n    - ansible.builtin.ping:\n", 'temps_max_seg' => 60]);

        $batch = app(ActionRunner::class)->launch($action->fresh(), $this->classroom->students()->get(), ['pc'], context: $this->classroom);

        $this->assertSame($this->classroom->id, $batch->modul_id);
        Queue::assertPushed(RunAction::class, 2);
    }

    public function test_only_admins_see_the_equips_of_the_library_course(): void
    {
        $this->import("equip,ip\nPC01,192.168.21.1\n");
        $pc = Student::where('usuari', 'pc01')->sole();

        $teacher = User::create(['nom' => 'Prof', 'email' => 'prof-aula@example.com', 'password' => 'secret', 'rol' => Role::Teacher, 'es_actiu' => true]);
        $this->actingAs($teacher);
        $this->assertFalse(Library::canManagePeople($teacher));
        $this->assertFalse(StudentResource::getEloquentQuery()->whereKey($pc->id)->exists());

        // Admin del curs Biblioteca: gestiona els equips (i els mòduls d'aula).
        Student::create(['usuari_id' => $teacher->id, 'curs_id' => $this->library->curs_id, 'cicle_id' => $this->library->cicle_id, 'rol' => MemberRole::CourseAdmin, 'usuari' => 'prof', 'nom_complet' => 'Prof', 'es_actiu' => true]);
        $this->assertTrue(Library::canManagePeople($teacher->fresh()));
        $this->assertTrue(StudentResource::getEloquentQuery()->whereKey($pc->id)->exists());
        $this->assertTrue($teacher->fresh()->modules()->whereKey($this->classroom->id)->exists());

        $admin = User::create(['nom' => 'Admin', 'email' => 'admin-aula@example.com', 'password' => 'secret', 'rol' => Role::Teacher, 'es_actiu' => true, 'es_admin' => true]);
        $this->assertTrue(Library::canManagePeople($admin));
    }
}
