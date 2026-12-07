<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Insumos usados en una unidad de maqueta (`docs/maqueta-componentes.md`). Al quitarlos se registra si volvieron al
 * stock o se gastaron; la fila queda con `removed_at` (no se borra: historial).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scale_model_supplies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equipment_unit_id')->constrained('equipment_units')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamp('removed_at')->nullable();
            // Al quitarlo: `devuelto` (volvió al stock) o `gastado` (se consumió en la maqueta).
            $table->string('removal_outcome', 20)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['equipment_unit_id', 'removed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scale_model_supplies');
    }
};
