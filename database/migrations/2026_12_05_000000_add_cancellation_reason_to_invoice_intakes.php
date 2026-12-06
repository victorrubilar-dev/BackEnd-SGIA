<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Por qué se anuló el ingreso; queda también en la auditoría para el admin. */
    public function up(): void
    {
        Schema::table('invoice_intakes', function (Blueprint $table) {
            $table->text('cancellation_reason')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_intakes', function (Blueprint $table) {
            $table->dropColumn('cancellation_reason');
        });
    }
};
