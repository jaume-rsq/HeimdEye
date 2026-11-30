<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Persones per curs: professors i alumnes es gestionen igual.
 *
 * - usuaris.es_admin: admin de tota la instal·lació (abans, rol = admin).
 * - alumnes (cada fila = una persona en un curs) guanya rol (alumne, professor, admin del curs) i ordre
 *   (abans num_taula). Un usuari pot tenir una fila per curs: l'únic passa a ser (usuari_id, curs_id).
 * - modul_alumne guanya acces: propi (matriculat / l'imparteix) o lectura (mòdul alien).
 * - Els professors de modul_professor passen a ser persones del curs amb els seus mòduls com a propis.
 * - La X passa a ser una variable de la persona.
 *
 * Tot és additiu: num_taula, x, usuaris.rol i modul_professor es mantenen fins a la neteja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usuaris', function (Blueprint $table) {
            $table->boolean('es_admin')->default(false)->after('rol');
        });
        DB::table('usuaris')->where('rol', 'admin')->update(['es_admin' => true]);

        Schema::table('alumnes', function (Blueprint $table) {
            $table->string('rol', 20)->default('alumne')->after('cicle_id');
            $table->unsignedSmallInteger('ordre')->nullable()->after('nom_complet');
        });
        DB::table('alumnes')->update(['ordre' => DB::raw('num_taula')]);

        Schema::table('alumnes', function (Blueprint $table) {
            $table->dropUnique(['usuari_id']);
            $table->unique(['usuari_id', 'curs_id']);
        });

        Schema::table('modul_alumne', function (Blueprint $table) {
            $table->string('acces', 10)->default('propi');
        });

        $now = now();

        // La X, a les variables de la persona (si no en tenia ja una de pròpia).
        foreach (DB::table('alumnes')->whereNotNull('x')->get(['id', 'x']) as $row) {
            $exists = DB::table('variables')->where('alumne_id', $row->id)->where('clau', 'x')->exists();
            if (! $exists) {
                DB::table('variables')->insert(['nivell' => 'alumne', 'alumne_id' => $row->id, 'clau' => 'x', 'valor' => (string) $row->x, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // Cada professor passa a tenir una fitxa a cada curs on imparteix algun mòdul.
        $teaching = DB::table('modul_professor')
            ->join('moduls', 'moduls.id', '=', 'modul_professor.modul_id')
            ->join('usuaris', 'usuaris.id', '=', 'modul_professor.usuari_id')
            ->get(['modul_professor.usuari_id', 'moduls.id as modul_id', 'moduls.curs_id', 'moduls.cicle_id', 'usuaris.nom', 'usuaris.email']);

        foreach ($teaching as $row) {
            $person = DB::table('alumnes')->where('usuari_id', $row->usuari_id)->where('curs_id', $row->curs_id)->first();
            if ($person === null) {
                $usuari = strtolower((string) strstr($row->email, '@', true)) ?: 'professor'.$row->usuari_id;
                // L'usuari és únic dins del curs: si ja hi ha un alumne amb el mateix, s'hi afegeix un sufix.
                $base = $usuari;
                for ($n = 2; DB::table('alumnes')->where('curs_id', $row->curs_id)->where('usuari', $usuari)->exists(); $n++) {
                    $usuari = "{$base}{$n}";
                }
                $id = DB::table('alumnes')->insertGetId([
                    'usuari_id' => $row->usuari_id,
                    'curs_id' => $row->curs_id,
                    'cicle_id' => $row->cicle_id,
                    'rol' => 'professor',
                    'usuari' => $usuari,
                    'nom_complet' => $row->nom,
                    'es_actiu' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                // Ja tenia fitxa en aquest curs (p. ex. d'alumne de prova): passa a professor i conserva l'entorn.
                $id = $person->id;
                DB::table('alumnes')->where('id', $id)->update(['rol' => 'professor']);
            }

            DB::table('modul_alumne')->updateOrInsert(['alumne_id' => $id, 'modul_id' => $row->modul_id], ['acces' => 'propi']);
        }
    }

    public function down(): void
    {
        // Les fitxes de professor que va crear up() no tenen res penjat d'elles llevat dels mòduls.
        $created = DB::table('alumnes')->where('rol', '!=', 'alumne')->whereNull('num_taula')->pluck('id');
        DB::table('modul_alumne')->whereIn('alumne_id', $created)->delete();
        DB::table('alumnes')->whereIn('id', $created)->delete();

        Schema::table('modul_alumne', fn (Blueprint $table) => $table->dropColumn('acces'));
        Schema::table('alumnes', function (Blueprint $table) {
            $table->dropUnique(['usuari_id', 'curs_id']);
            $table->unique(['usuari_id']);
            $table->dropColumn(['rol', 'ordre']);
        });
        Schema::table('usuaris', fn (Blueprint $table) => $table->dropColumn('es_admin'));
    }
};
