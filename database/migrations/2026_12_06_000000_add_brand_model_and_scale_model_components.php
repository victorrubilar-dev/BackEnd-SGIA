<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca y modelo opcionales del producto, y unidades de equipo montadas dentro de una
 * unidad de maqueta (`docs/maqueta-componentes.md`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('brand', 100)->nullable()->after('description');
            $table->string('model', 100)->nullable()->after('brand');
        });

        Schema::table('equipment_units', function (Blueprint $table) {
            $table->foreignId('parent_unit_id')->nullable()->after('product_id')
                ->constrained('equipment_units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('equipment_units', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_unit_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['brand', 'model']);
        });
    }
};
