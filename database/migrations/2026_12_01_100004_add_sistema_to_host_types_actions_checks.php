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

        $winrm = DB::table('variables')->where('nivell', 'equip')->whereNotNull('tipus_equip_id')
            ->where('clau', 'ansible_connection')->where('valor', 'winrm')->pluck('tipus_equip_id');
        DB::table('tipus_equip')->whereIn('id', $winrm)->update(['sistema' => 'windows']);
    }

    public function down(): void
    {
        foreach (['tipus_equip', 'accions', 'checks'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('sistema'));
        }
    }
};
