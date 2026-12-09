<?php

namespace App\Support;

use App\Enums\MemberRole;
use App\Enums\Role;
use App\Models\Module;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Importa una llista de persones a un mòdul (comes o tabuladors, així es pot enganxar directament del
 * full de càlcul). Columnes obligatòries: email i alumne (el nom). Opcionals: taula o ordre, rol
 * (alumne, professor, admin) i usuari. Qualsevol altra columna es desa com a variable de la persona.
 * Per compatibilitat amb la llista de l'aula: xarxa → xarxa_aula, alum → nom_alum, i si no hi ha
 * columna x es calcula X = 20 + ordre.
 *
 * En un mòdul d'aula, cada fila és un equip: columna obligatòria equip (el nom, p. ex. PC01), sense
 * correu ni usuari d'accés; la resta (ip, mac...) són variables de l'equip.
 *
 * plan() compara la llista amb el que hi ha sense tocar res; apply() aplica el pla.
 * Els alumnes que ja no hi són es poden marcar inactius, però mai s'esborren.
 */
class StudentImporter
{
    public const COLUMNS = ['alumne', 'email'];

    /** Columnes obligatòries en un mòdul d'aula. */
    public const EQUIP_COLUMNS = ['equip'];

    /** Columnes que no són variables. */
    private const FIXED = ['alumne', 'email', 'taula', 'ordre', 'rol', 'usuari', 'equip'];

    /** Noms de variable de les columnes de la llista de l'aula. */
    private const RENAMED = ['xarxa' => 'xarxa_aula', 'alum' => 'nom_alum'];

    /**
     * @return list<array<string, string>>
     *
     * @throws InvalidArgumentException si falta alguna columna
     */
    public function parse(string $text, bool $equips = false): array
    {
        $required = $equips ? self::EQUIP_COLUMNS : self::COLUMNS;
        $text = str_replace(["\r\n", "\r"], "\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $text)));
        if ($text === '') {
            return [];
        }

        $lines = explode("\n", $text);
        $separator = str_contains($lines[0], "\t") ? "\t" : ',';
        $header = array_map(fn ($h) => strtolower(trim($h)), str_getcsv(array_shift($lines), $separator, escape: ''));
        if ($missing = array_diff($required, $header)) {
            throw new InvalidArgumentException('Falten columnes: '.implode(', ', $missing).'. Cal com a mínim: '.implode(', ', $required).'.');
        }

        $rows = [];
        foreach ($lines as $number => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = array_map('trim', str_getcsv($line, $separator, escape: ''));
            if (count($cells) !== count($header)) {
                throw new InvalidArgumentException('La línia '.($number + 2).' té '.count($cells).' columnes i la capçalera en té '.count($header).'.');
            }
            $rows[] = array_combine($header, $cells);
        }

        return $rows;
    }

    /**
     * Dades de la persona a partir d'una fila: usuari = part del correu abans de l'@ (si no hi ha
     * columna usuari), ordre = número de la taula.
     *
     * @param  array<string, string>  $row
     * @return array{usuari: string, email: string, nom_complet: string, ordre: ?int, rol: MemberRole, variables: array<string, string>}
     */
    public function attributes(array $row, bool $equips = false): array
    {
        if ($equips) {
            return $this->equipAttributes($row);
        }
        if (! str_contains($row['email'] ?? '', '@')) {
            throw new InvalidArgumentException('Fila no vàlida: correu «'.($row['email'] ?? '').'».');
        }

        $order = null;
        $rawOrder = $row['ordre'] ?? $row['taula'] ?? '';
        if ($rawOrder !== '') {
            $digits = preg_replace('/\D/', '', $rawOrder);
            // L'ordre 0 és vàlid; el que no ho és és un ordre sense cap número.
            if ($digits === '') {
                throw new InvalidArgumentException("Fila no vàlida: ordre «{$rawOrder}» de {$row['email']}.");
            }
            $order = (int) $digits;
        }

        $role = MemberRole::tryFrom(strtolower(trim($row['rol'] ?? '')) ?: MemberRole::Student->value);
        if ($role === null) {
            throw new InvalidArgumentException("Rol «{$row['rol']}» no vàlid per a {$row['email']}: alumne, professor o admin.");
        }

        $variables = [];
        foreach ($row as $column => $value) {
            if (! in_array($column, self::FIXED, true) && $column !== '' && $value !== '') {
                $variables[self::RENAMED[$column] ?? $column] = $value;
            }
        }
        if (! array_key_exists('x', $variables) && $order !== null && array_key_exists('xarxa', $row)) {
            $variables['x'] = (string) (20 + $order);
        }

        return [
            'usuari' => strtolower(trim($row['usuari'] ?? '') ?: strstr($row['email'], '@', true)),
            'email' => strtolower($row['email']),
            'nom_complet' => $row['alumne'],
            'ordre' => $order,
            'rol' => $role,
            'variables' => $variables,
        ];
    }

    /**
     * Un equip d'un mòdul d'aula: nom = columna equip, usuari = el mateix en minúscules (o la columna
     * usuari), sense correu; ordre = columna ordre o, si no n'hi ha, els números del nom (PC07 → 7).
     *
     * @param  array<string, string>  $row
     * @return array{usuari: string, email: string, nom_complet: string, ordre: ?int, rol: MemberRole, variables: array<string, string>}
     */
    private function equipAttributes(array $row): array
    {
        $name = trim($row['equip'] ?? '');
        $user = strtolower(trim($row['usuari'] ?? '') ?: preg_replace('/[^A-Za-z0-9_.-]+/', '-', $name));
        if ($name === '' || $user === '') {
            throw new InvalidArgumentException('Fila no vàlida: equip sense nom.');
        }
        $digits = preg_replace('/\D/', '', ($row['ordre'] ?? $row['taula'] ?? '') ?: $name);

        $variables = [];
        foreach ($row as $column => $value) {
            if (! in_array($column, self::FIXED, true) && $column !== '' && $value !== '') {
                $variables[$column] = $value;
            }
        }

        return [
            'usuari' => $user,
            'email' => '',
            'nom_complet' => $name,
            'ordre' => $digits === '' ? null : (int) $digits,
            'rol' => MemberRole::Student,
            'variables' => $variables,
        ];
    }

    /**
     * Què passaria si s'importés la llista al mòdul.
     *
     * @param  list<array<string, string>>  $rows
     * @return array{nous: list<array<string, mixed>>, canvis: list<array{student: Student, data: array<string, mixed>, diferencies: array<string, array{0: mixed, 1: mixed}>}>, iguals: int, absents: list<Student>}
     */
    public function plan(Module $module, array $rows): array
    {
        $people = Student::where('curs_id', $module->curs_id)->with(['user', 'modules'])->get();
        $existing = $people->keyBy('usuari');
        $byEmail = $people->filter(fn (Student $s) => $s->user !== null)->keyBy(fn (Student $s) => strtolower($s->user->email));
        $plan = ['nous' => [], 'canvis' => [], 'iguals' => 0, 'absents' => []];
        $seen = [];
        $emails = [];

        $equips = $module->isClassroom();
        foreach ($rows as $row) {
            $data = $this->attributes($row, $equips);
            if (isset($seen[$data['usuari']])) {
                throw new InvalidArgumentException("La persona {$data['usuari']} surt dues vegades.");
            }
            $seen[$data['usuari']] = true;
            if ($data['email'] !== '') {
                $emails[$data['email']] = true;
            }

            $student = ($data['email'] !== '' ? $byEmail->get($data['email']) : null) ?? $existing->get($data['usuari']);
            if ($student === null) {
                $plan['nous'][] = $data;

                continue;
            }

            $diff = [];
            foreach (['nom_complet', 'ordre'] as $field) {
                if ((string) $student->{$field} !== (string) $data[$field]) {
                    $diff[$field] = [$student->{$field}, $data[$field]];
                }
            }
            if ($student->rol !== $data['rol']) {
                $diff['rol'] = [$student->rol->label(), $data['rol']->label()];
            }
            foreach ($data['variables'] as $key => $value) {
                if (($student->variables[$key] ?? null) !== $value) {
                    $diff[$key] = [$student->variables[$key] ?? null, $value];
                }
            }
            if (! $equips && $student->user?->email !== $data['email']) {
                $diff['email'] = [$student->user?->email, $data['email']];
            }
            if (! $student->es_actiu) {
                $diff['es_actiu'] = ['no', 'sí'];
            }
            if (! $student->modules->contains('id', $module->id)) {
                $diff['mòdul'] = ['no matriculat', 'matriculat'];
            }

            if ($diff === []) {
                $plan['iguals']++;
            } else {
                $plan['canvis'][] = ['student' => $student, 'data' => $data, 'diferencies' => $diff];
            }
        }

        $plan['absents'] = $module->students()
            ->onlyStudents()
            ->with('user')
            ->where('es_actiu', true)
            ->orderBy('ordre')
            ->get()
            ->reject(fn (Student $s) => isset($seen[$s->usuari]) || isset($emails[strtolower((string) $s->user?->email)]))
            ->values()
            ->all();

        return $plan;
    }

    /**
     * Aplica la llista: crea i actualitza persones (i el seu usuari), les posa al mòdul com a propi
     * i, si es demana, marca inactius els que ja no hi són.
     *
     * @param  list<array<string, string>>  $rows
     * @param  int|null  $groupId  grup-classe on van tots els alumnes de la llista
     * @return array{nous: int, canvis: int, desactivats: int}
     */
    public function apply(Module $module, array $rows, bool $deactivateMissing = true, ?int $groupId = null): array
    {
        $plan = $this->plan($module, $rows);

        DB::transaction(function () use ($module, $rows, $plan, $deactivateMissing, $groupId) {
            $listed = [];
            $equips = $module->isClassroom();
            foreach ([...$plan['nous'], ...array_column($plan['canvis'], 'data')] as $data) {
                if ($equips) {
                    // Un equip no té usuari d'accés: només la fitxa, amb les seves variables.
                    $student = Student::firstOrNew(['curs_id' => $module->curs_id, 'usuari' => $data['usuari']]);
                    $student->fill([
                        'cicle_id' => $student->cicle_id ?? $module->cicle_id,
                        'rol' => $data['rol'],
                        'nom_complet' => $data['nom_complet'],
                        'ordre' => $data['ordre'],
                        'es_actiu' => true,
                    ])->save();
                    $student->update(['variables' => [...$student->variables ?? [], ...$data['variables']]]);
                    $student->modules()->syncWithoutDetaching([$module->id]);

                    continue;
                }
                $user = User::firstOrNew(['email' => $data['email']]);
                if (! $user->exists) {
                    // usuaris.rol ja no decideix res (ho fa el rol de la fitxa), però la columna és obligatòria.
                    $user->rol = $data['rol'] === MemberRole::Student ? Role::Student : Role::Teacher;
                }
                // El nom d'un professor o admin no el canvia una llista de classe.
                if (! $user->exists || ! $user->isTeacher()) {
                    $user->nom = $data['nom_complet'];
                }
                $user->save();
                $student = Student::where('curs_id', $module->curs_id)->where('usuari_id', $user->id)->first()
                    ?? Student::firstOrNew(['curs_id' => $module->curs_id, 'usuari' => $data['usuari']]);
                $student->fill([
                    'usuari_id' => $user->id,
                    'cicle_id' => $student->cicle_id ?? $module->cicle_id,
                    'rol' => $data['rol'],
                    'nom_complet' => $data['nom_complet'],
                    'ordre' => $data['ordre'],
                    'es_actiu' => true,
                ])->save();
                // Les variables de la llista s'afegeixen a les pròpies que ja hi hagués.
                $student->update(['variables' => [...$student->variables ?? [], ...$data['variables']]]);
                $student->modules()->syncWithoutDetaching([$module->id]);
            }
            // Els que no canvien també són a la llista (per al grup).
            $unchanged = Student::where('curs_id', $module->curs_id)->whereIn('usuari', array_map(fn (array $row) => $this->attributes($row, $equips)['usuari'], $rows))->pluck('id')->all();
            $listed = array_merge($listed, $unchanged, Student::where('curs_id', $module->curs_id)
                ->whereHas('user', fn ($q) => $q->whereIn('email', array_filter(array_map(fn (array $row) => $this->attributes($row, $equips)['email'], $rows))))->pluck('id')->all());

            if ($deactivateMissing) {
                Student::whereKey(array_map(fn (Student $s) => $s->id, $plan['absents']))->update(['es_actiu' => false]);
            }

            // Amb un grup, tots els de la llista (també els que no canvien) s'hi afegeixen (sense treure'ls dels altres).
            if ($groupId) {
                Student::whereKey(array_unique($listed))->get()->each(fn (Student $s) => $s->groups()->syncWithoutDetaching([$groupId]));
            }
        });

        return [
            'nous' => count($plan['nous']),
            'canvis' => count($plan['canvis']),
            'desactivats' => $deactivateMissing ? count($plan['absents']) : 0,
        ];
    }
}
