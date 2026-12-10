<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Insumo devuelto como `consumido`: cuántos se gastaron; el resto volvió al stock.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loan_items', function (Blueprint $table) {
            $table->unsignedInteger('consumed_quantity')->default(0)->after('returned_quantity');
        });
    }

    public function down(): void
    {
        Schema::table('loan_items', function (Blueprint $table) {
            $table->dropColumn('consumed_quantity');
        });
    }
};
