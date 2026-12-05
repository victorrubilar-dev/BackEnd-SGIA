<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Factura que llega directo, sin orden de compra: descuenta del presupuesto elegido y no se asocia sola a una OC. */
    public function up(): void
    {
        Schema::table('invoice_intakes', function (Blueprint $table) {
            $table->boolean('without_purchase')->default(false)->after('purchase_id');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_intakes', function (Blueprint $table) {
            $table->dropColumn('without_purchase');
        });
    }
};
