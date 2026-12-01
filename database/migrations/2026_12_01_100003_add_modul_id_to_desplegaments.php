<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un desplegament d'una acció de la biblioteca es fa en un mòdul de context (alumnes, variables,
 * equips i secrets). Buit: el de l'acció.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('desplegaments', function (Blueprint $table) {
            $table->foreignId('modul_id')->nullable()->after('accio_id')->constrained('moduls')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('desplegaments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('modul_id');
        });
    }
};
