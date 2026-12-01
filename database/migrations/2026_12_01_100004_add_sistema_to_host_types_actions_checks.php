<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sistema (windows, linux, mikrotik) dels tipus d'equip i de les accions i checks: a la biblioteca,
 * en llançar-los només surten els tipus d'equip del mateix sistema. Els tipus que es connecten
 * per WinRM queden com a Windows; la resta, sense sistema (es pot posar a l'Inventari).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['tipus_equip', 'accions', 'checks'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('sistema')->nullable();
            });
        }

        foreach (DB::table('tipus_equip')->whereNotNull('variables_connexio')->get(['id', 'variables_connexio']) as $type) {
            $vars = json_decode((string) $type->variables_connexio, true);
            if (is_array($vars) && ($vars['ansible_connection'] ?? null) === 'winrm') {
                DB::table('tipus_equip')->where('id', $type->id)->update(['sistema' => 'windows']);
            }
        }
    }

    public function down(): void
    {
        foreach (['tipus_equip', 'accions', 'checks'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('sistema'));
        }
    }
};
