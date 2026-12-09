<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desplegaments: aplicar una acció a uns alumnes (els seus equips) fins que tots estiguin bé.
 * Cada intent és un lot d'execucions normal (execucions + execucions_accio) lligat al desplegament.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desplegaments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accio_id')->constrained('accions')->cascadeOnDelete();
            $table->json('parametres')->nullable();
            $table->json('tipus_equip')->nullable(); // noms dels tipus d'equip triats; buit = els del codi
            $table->unsignedInteger('cada_min')->default(60);
            $table->timestamp('fins_a')->nullable(); // null = sense límit
            $table->string('estat')->default('en_curs'); // App\Enums\DeploymentStatus
            $table->timestamp('proper_intent_a')->nullable();
            $table->unsignedInteger('intents')->default(0);
            $table->text('darrer_error')->nullable(); // l'acció no s'ha pogut llançar (codi, paràmetres...)
            $table->foreignId('creat_per')->nullable()->constrained('usuaris')->nullOnDelete();
            $table->foreignId('aturat_per')->nullable()->constrained('usuaris')->nullOnDelete();
            $table->timestamp('acabat_a')->nullable();
            $table->timestamps();

            $table->index(['estat', 'proper_intent_a']);
        });

        Schema::create('desplegament_objectius', function (Blueprint $table) {
            $table->id();
            $table->foreignId('desplegament_id')->constrained('desplegaments')->cascadeOnDelete();
            $table->foreignId('alumne_id')->constrained('alumnes')->cascadeOnDelete();
            $table->string('estat')->default('pendent'); // App\Enums\TargetStatus
            $table->unsignedInteger('intents')->default(0);
            $table->foreignId('darrer_lot_id')->nullable()->constrained('execucions')->nullOnDelete();
            $table->foreignId('versio_ok_id')->nullable()->constrained('versions_accio')->nullOnDelete();
            $table->timestamp('be_des_de')->nullable();
            $table->string('missatge')->nullable();
            $table->timestamps();

            $table->unique(['desplegament_id', 'alumne_id']);
        });

        Schema::table('execucions', function (Blueprint $table) {
            $table->foreignId('desplegament_id')->nullable()->after('llancat_per')->constrained('desplegaments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('execucions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('desplegament_id');
        });
        Schema::dropIfExists('desplegament_objectius');
        Schema::dropIfExists('desplegaments');
    }
};
