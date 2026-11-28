<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Facturas de compras anteriores (docs/facturas-anteriores.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_intakes', function (Blueprint $table) {
            $table->boolean('is_historical')->default(false);
            $table->string('historical_reason', 500)->nullable();
            $table->foreignId('career_id')->nullable()->constrained('careers')->nullOnDelete();
        });

        Schema::table('invoice_intake_items', function (Blueprint $table) {
            $table->boolean('add_to_stock')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_intake_items', fn (Blueprint $table) => $table->dropColumn('add_to_stock'));
        Schema::table('invoice_intakes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('career_id');
            $table->dropColumn(['is_historical', 'historical_reason']);
        });
    }
};
