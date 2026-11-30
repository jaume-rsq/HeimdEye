<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El codi, l'entorn (amb els valors dels secrets) i la màscara de les feines d'agent es desaven en
 * clar. Ara es desen xifrats (cast encrypted:array, columnes de text) i es buiden quan la feina acaba.
 * Les files ja acabades es buiden; les que encara esperen l'agent es xifren.
 *
 * També afegeix a execucions_accio el lot dels checks de verificació d'una acció d'agent, que es
 * llancen quan l'agent en torna el resultat.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> taula => estats en què la feina encara espera l'agent */
    private array $tables = [
        'execucions_accio' => ['pendent'],
        'feines_agent' => ['pendent', 'enviada'],
        'proves_agent' => ['pendent', 'enviada'],
    ];

    public function up(): void
    {
        foreach (array_keys($this->tables) as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->text('payload_agent')->nullable()->change();
                $t->text('mascara_agent')->nullable()->change();
            });
        }

        Schema::table('execucions_accio', function (Blueprint $t) {
            $t->foreignId('execucio_verificacio_id')->nullable()->constrained('execucions')->nullOnDelete();
        });

        foreach ($this->tables as $table => $waiting) {
            DB::table($table)->whereNotIn('estat', $waiting)
                ->update(['payload_agent' => null, 'mascara_agent' => null]);

            DB::table($table)->whereIn('estat', $waiting)
                ->where(fn ($q) => $q->whereNotNull('payload_agent')->orWhereNotNull('mascara_agent'))
                ->orderBy('id')
                ->each(function (object $row) use ($table) {
                    DB::table($table)->where('id', $row->id)->update([
                        'payload_agent' => $row->payload_agent === null ? null : Crypt::encryptString($row->payload_agent),
                        'mascara_agent' => $row->mascara_agent === null ? null : Crypt::encryptString($row->mascara_agent),
                    ]);
                });
        }
    }

    public function down(): void
    {
        Schema::table('execucions_accio', function (Blueprint $t) {
            $t->dropConstrainedForeignId('execucio_verificacio_id');
        });

        // Les dades xifrades no es poden tornar a JSON sense la clau: es buiden.
        foreach (array_keys($this->tables) as $table) {
            DB::table($table)->update(['payload_agent' => null, 'mascara_agent' => null]);
        }
    }
};
