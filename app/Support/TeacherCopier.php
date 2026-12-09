<?php

namespace App\Support;

use App\Enums\MemberRole;
use App\Models\Module;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

/**
 * Copia els professors (i admins del curs) d'un curs a un altre: per a cadascun crea la fitxa al curs
 * nou amb el mateix rol, i hi posa els mòduls propis i aliens que tenen el mateix codi al curs nou.
 * Qui ja té fitxa al curs nou no es toca.
 */
class TeacherCopier
{
    /** @return array{copiats: int, ja_hi_eren: int} */
    public function copy(int $fromCourseId, int $toCourseId): array
    {
        $result = ['copiats' => 0, 'ja_hi_eren' => 0];
        $targetModules = Module::where('curs_id', $toCourseId)->whereNotNull('codi')->get()->keyBy('codi');

        $teachers = Student::where('curs_id', $fromCourseId)
            ->where('es_actiu', true)
            ->whereIn('rol', [MemberRole::Teacher->value, MemberRole::CourseAdmin->value])
            ->whereNotNull('usuari_id')
            ->with(['modules', 'readModules'])
            ->get();

        DB::transaction(function () use ($teachers, $toCourseId, $targetModules, &$result) {
            foreach ($teachers as $teacher) {
                if (Student::where('curs_id', $toCourseId)->where('usuari_id', $teacher->usuari_id)->exists()) {
                    $result['ja_hi_eren']++;

                    continue;
                }

                $copy = Student::create([
                    'usuari_id' => $teacher->usuari_id,
                    'curs_id' => $toCourseId,
                    'cicle_id' => $teacher->cicle_id,
                    'rol' => $teacher->rol,
                    'usuari' => Student::freeUsername($toCourseId, $teacher->usuari),
                    'nom_complet' => $teacher->nom_complet,
                    'es_actiu' => true,
                ]);
                $map = fn ($modules) => $modules->map(fn (Module $m) => $targetModules->get($m->codi)?->id)->filter()->unique()->values()->all();
                $own = $map($teacher->modules);
                $copy->modules()->syncWithoutDetaching($own);
                $copy->readModules()->syncWithoutDetaching(array_diff($map($teacher->readModules), $own));
                $result['copiats']++;
            }
        });

        return $result;
    }
}
