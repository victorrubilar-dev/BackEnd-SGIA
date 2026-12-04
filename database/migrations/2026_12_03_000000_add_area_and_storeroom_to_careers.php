<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Carreras de las tres áreas de la sede (`docs/panol-por-carrera.md`): área, pañol sugerido y códigos de 2 o 3 letras
 * (antes solo ISD, II, IC y AP, también en `code_sequences`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('careers', function (Blueprint $table) {
            $table->string('area', 100)->nullable();
            $table->foreignId('storeroom_id')->nullable()->constrained('storerooms')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE careers DROP CONSTRAINT IF EXISTS careers_code_check');
        DB::statement("ALTER TABLE careers ADD CONSTRAINT careers_code_check CHECK (code ~ '^[A-Z]{2,3}$')");
        DB::statement('ALTER TABLE code_sequences DROP CONSTRAINT IF EXISTS code_sequences_career_check');
        DB::statement("ALTER TABLE code_sequences ADD CONSTRAINT code_sequences_career_check CHECK (career ~ '^[A-Z]{2,3}$')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE careers DROP CONSTRAINT IF EXISTS careers_code_check');
        DB::statement("ALTER TABLE careers ADD CONSTRAINT careers_code_check CHECK (code IN ('ISD','II','IC','AP'))");
        DB::statement('ALTER TABLE code_sequences DROP CONSTRAINT IF EXISTS code_sequences_career_check');
        DB::statement("ALTER TABLE code_sequences ADD CONSTRAINT code_sequences_career_check CHECK (career IN ('ISD','II','IC','AP'))");

        Schema::table('careers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('storeroom_id');
            $table->dropColumn('area');
        });
    }
};
