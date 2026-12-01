<?php

namespace Tests\Feature;

use App\Enums\Level;
use App\Enums\MemberRole;
use App\Enums\Role;
use App\Models\AcademicYear;
use App\Models\Check;
use App\Models\Module;
use App\Models\Student;
use App\Models\User;
use App\Support\Leaderboard;
use App\Support\StudentImporter;
use App\Support\TeacherCopier;
use App\Support\VariableResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Persones per curs: una fitxa per curs amb rol, mòduls propis i aliens, ordre i variables. */
class PeoplePerCourseTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Module $module;

    private AcademicYear $next;

    private Module $nextModule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->module = Module::where('codi', '9991')->firstOrFail();
        $this->next = AcademicYear::create(['nom' => '2027/28', 'data_inici' => '2027-09-01', 'data_fi' => '2028-06-30', 'es_actual' => false]);
        $this->nextModule = Module::create([
            'curs_id' => $this->next->id, 'cicle_id' => $this->module->cicle_id, 'tipus' => $this->module->tipus,
            'codi' => '9991', 'nom' => $this->module->nom,
        ]);
    }

    private function teacher(string $email = 'prof@example.com'): User
    {
        return User::create(['nom' => 'Prof', 'email' => $email, 'password' => 'secret', 'es_actiu' => true]);
    }

    public function test_a_student_gets_a_new_record_in_the_next_course(): void
    {
        $student = $this->module->students()->orderBy('ordre')->firstOrFail();
        $email = $student->user->email;

        $result = app(StudentImporter::class)->apply($this->nextModule, [
            ['alumne' => $student->nom_complet, 'email' => $email, 'taula' => '7'],
        ], deactivateMissing: false);

        $this->assertSame(1, $result['nous']);
        $this->assertSame(2, Student::where('usuari_id', $student->usuari_id)->count());
        $this->assertSame(7, Student::where('usuari_id', $student->usuari_id)->where('curs_id', $this->next->id)->value('ordre'));
        // La fitxa de l'any anterior no es toca.
        $this->assertSame($student->ordre, $student->fresh()->ordre);
    }

    public function test_the_importer_reads_the_role_and_free_columns(): void
    {
        $data = app(StudentImporter::class)->attributes(['alumne' => 'Pere', 'email' => 'pere@example.com', 'rol' => 'professor', 'ip_publica' => '203.0.113.5']);

        $this->assertSame(MemberRole::Teacher, $data['rol']);
        $this->assertNull($data['ordre']);
        $this->assertSame(['ip_publica' => '203.0.113.5'], $data['variables']);

        // La llista de l'aula: xarxa → xarxa_aula, alum → nom_alum, X = 20 + taula.
        $legacy = app(StudentImporter::class)->attributes(['xarxa' => '198.51.100.16/28', 'taula' => 'Taula03', 'alumne' => 'Ada', 'email' => 'ada@example.com', 'alum' => 'alum03']);
        $this->assertSame(3, $legacy['ordre']);
        $this->assertSame(['xarxa_aula' => '198.51.100.16/28', 'nom_alum' => 'alum03', 'x' => '23'], $legacy['variables']);
    }

    public function test_order_is_a_template_variable(): void
    {
        $student = $this->module->students()->orderBy('ordre')->firstOrFail();
        $vars = app(VariableResolver::class)->resolve($student, $this->module);

        $this->assertSame(sprintf('%02d', $student->ordre), $vars['ordre']);
        $this->assertArrayNotHasKey('num_taula', $vars);
        $this->assertSame((string) (20 + $student->ordre), $vars['x']);
    }

    public function test_the_old_num_taula_name_is_rewritten_to_ordre(): void
    {
        $migration = require database_path('migrations/2026_12_01_000002_rename_num_taula_to_ordre.php');

        $this->assertSame('srv{{ordre}} $HE_ORDRE {{ ordre }} nom_taula', $migration::rename('srv{{num_taula}} $HE_NUM_TAULA {{ num_taula }} nom_taula'));

        $type = $this->module->hostTypes()->create(['nom' => 'vell', 'grup_ansible' => 'vells', 'nom_host' => 'vell{{num_taula}}', 'adreca' => '127.0.0.1', 'posicio' => 9]);
        $migration->up();
        $this->assertSame('vell{{ordre}}', $type->fresh()->nom_host);
    }

    public function test_a_teacher_is_evaluated_only_with_an_environment_and_never_on_the_leaderboard(): void
    {
        $user = $this->teacher();
        $user->teach($this->module);
        $member = Student::where('usuari_id', $user->id)->firstOrFail();

        $this->assertSame(MemberRole::Teacher, $member->rol);
        $this->assertFalse($this->module->students()->whereKey($member->id)->exists());

        $member->ownVariables()->create(['nivell' => Level::Student, 'clau' => 'x', 'valor' => '99']);
        $this->assertTrue($this->module->students()->whereKey($member->id)->exists());

        $board = app(Leaderboard::class)->build($this->module);
        $this->assertFalse(collect($board['rows'])->contains(fn (array $r) => $r['student']->id === $member->id));
    }

    public function test_own_modules_are_editable_and_foreign_ones_read_only(): void
    {
        $user = $this->teacher();
        $member = $this->nextModule->addTeacher($user);
        $member->readModules()->attach($this->module->id);

        $check = Check::whereHas('task.block', fn ($q) => $q->where('modul_id', $this->module->id))->firstOrFail();

        $this->assertTrue($user->isTeacher());
        $this->assertSame([$this->nextModule->id], $user->modules()->pluck('moduls.id')->all());
        $this->assertSame([$this->module->id], $user->readModules()->pluck('moduls.id')->all());
        $this->assertFalse($user->canEditCheck($check));
    }

    public function test_a_course_admin_manages_every_module_of_the_course(): void
    {
        $user = $this->teacher();
        Student::create([
            'usuari_id' => $user->id, 'curs_id' => $this->module->curs_id, 'cicle_id' => $this->module->cicle_id,
            'rol' => MemberRole::CourseAdmin, 'usuari' => 'prof', 'nom_complet' => 'Prof', 'es_actiu' => true,
        ]);

        $this->assertTrue($user->isTeacher());
        $this->assertFalse($user->isAdmin());
        $this->assertEqualsCanonicalizing(
            Module::where('curs_id', $this->module->curs_id)->pluck('id')->all(),
            $user->modules()->pluck('moduls.id')->all(),
        );
    }

    public function test_teachers_are_copied_to_the_next_course_with_modules_by_code(): void
    {
        $user = $this->teacher();
        $user->teach($this->module);
        $teachers = Student::where('curs_id', $this->module->curs_id)->where('rol', '!=', 'alumne')->count();

        $result = app(TeacherCopier::class)->copy($this->module->curs_id, $this->next->id);

        $this->assertSame(['copiats' => $teachers, 'ja_hi_eren' => 0], $result);
        $copy = Student::where('usuari_id', $user->id)->where('curs_id', $this->next->id)->firstOrFail();
        $this->assertSame(MemberRole::Teacher, $copy->rol);
        $this->assertSame([$this->nextModule->id], $copy->modules()->pluck('moduls.id')->all());

        // Una segona vegada no duplica.
        $this->assertSame(['copiats' => 0, 'ja_hi_eren' => $teachers], app(TeacherCopier::class)->copy($this->module->curs_id, $this->next->id));
    }

    public function test_panel_access_follows_the_records(): void
    {
        $student = $this->module->students()->orderBy('ordre')->firstOrFail()->user;
        $this->assertFalse($student->isTeacher());
        $this->actingAs($student)->get('/admin')->assertRedirect('/alumne');

        $admin = User::create(['nom' => 'Admin', 'email' => 'cap@example.com', 'password' => 'secret', 'rol' => Role::Admin, 'es_actiu' => true]);
        $this->assertTrue($admin->isAdmin());
    }
}
