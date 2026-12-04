<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ficha de registro de mantenimiento: qué se le hizo al equipo en palabras (las siglas del
 * checklist se olvidan) y la orden de compra del servicio externo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maintenance_records', function (Blueprint $table) {
            $table->text('activity_description')->nullable()->after('technical_notes');
            $table->string('purchase_order_number', 50)->nullable()->after('repair_cost');
        });
    }

    public function down(): void
    {
        Schema::table('maintenance_records', function (Blueprint $table) {
            $table->dropColumn(['activity_description', 'purchase_order_number']);
        });
    }
};
