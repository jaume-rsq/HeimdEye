<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Una persona pot ser de diversos grups del seu curs (p. ex. un repetidor amb mòduls de 1r i de 2n).
 * Els grups passen a la taula grup_alumne; alumnes.grup_id es manté fins a la neteja però ja no es fa servir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grup_alumne', function (Blueprint $table) {
            $table->foreignId('grup_id')->constrained('grups')->cascadeOnDelete();
            $table->foreignId('alumne_id')->constrained('alumnes')->cascadeOnDelete();
            $table->primary(['grup_id', 'alumne_id']);
        });

        DB::table('grup_alumne')->insertUsing(['grup_id', 'alumne_id'],
            DB::table('alumnes')->whereNotNull('grup_id')->select('grup_id', 'id'));
    }

    public function down(): void
    {
        Schema::dropIfExists('grup_alumne');
    }
};
