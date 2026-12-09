<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Oblidar num_taula: les plantilles, el codi dels checks i accions, els paràmetres i els textos
 * passen a fer servir ordre ({{ ordre }}, $HE_ORDRE). El valor és el mateix (dues xifres).
 *
 * Només es canvia la paraula sencera (num_taula → ordre, HE_NUM_TAULA → HE_ORDRE), fila a fila.
 * No es desfà: down() no pot saber quins «ordre» eren abans «num_taula».
 */
return new class extends Migration
{
    /** @var array<string, list<string>> taula => columnes de text o json */
    private const COLUMNS = [
        'versions_check' => ['codi', 'parametres'],
        'versions_accio' => ['codi', 'parametres'],
        'variables' => ['valor', 'descripcio'],
        'tipus_equip' => ['nom_host', 'adreca', 'grup_ansible'],
        'opcions_incidencia' => ['parametres', 'simptoma'],
        'incidencies' => ['simptoma', 'notes'],
        'checks' => ['descripcio'],
        'accions' => ['descripcio'],
        'tasques' => ['enunciat'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $rows = DB::table($table)
                    ->where(fn ($q) => $q->where($column, 'like', '%num_taula%')->orWhere($column, 'like', '%NUM_TAULA%'))
                    ->get(['id', $column]);
                foreach ($rows as $row) {
                    $new = self::rename((string) $row->{$column});
                    if ($new !== $row->{$column}) {
                        DB::table($table)->where('id', $row->id)->update([$column => $new]);
                    }
                }
            }
        }
    }

    public function down(): void {}

    public static function rename(string $text): string
    {
        return preg_replace(['/\bHE_NUM_TAULA\b/', '/\bnum_taula\b/'], ['HE_ORDRE', 'ordre'], $text);
    }
};
