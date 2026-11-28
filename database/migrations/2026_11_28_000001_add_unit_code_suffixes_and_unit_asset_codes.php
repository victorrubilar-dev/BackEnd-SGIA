<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Códigos de unidad con número compartido por producto y código de activo por unidad
 * (`docs/codigos-unidad.md`). Renumera las unidades existentes; `down()` no restaura sus códigos.
 */
return new class extends Migration
{
    private const SYSTEM_CODE = '^(EQP|MAQ|PRO)-(ISD|II|IC|AP)-[0-9]{6}$';

    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('unit_code_base', 100)->nullable();
            $table->unsignedInteger('unit_code_last')->default(0);
        });

        Schema::table('equipment_units', function (Blueprint $table) {
            $table->string('codigo_activo', 40)->nullable()->index();
            $table->string('codigo_activo_base', 30)->nullable();
            $table->unsignedInteger('codigo_activo_seq')->nullable();
        });

        $this->renumber();
    }

    public function renumber(): void
    {
        $units = DB::table('equipment_units')
            ->whereRaw('code ~ ?', [self::SYSTEM_CODE])
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'product_id', 'code'])
            ->groupBy('product_id');

        foreach ($units as $productId => $group) {
            $base = $group->first()->code;

            foreach ($group->values() as $index => $unit) {
                DB::table('equipment_units')->where('id', $unit->id)
                    ->update(['code' => sprintf('%s-%02d', $base, $index + 1)]);
            }

            DB::table('products')->where('id', $productId)
                ->update(['unit_code_base' => $base, 'unit_code_last' => $group->count()]);
        }
    }

    public function down(): void
    {
        Schema::table('equipment_units', function (Blueprint $table) {
            $table->dropIndex(['codigo_activo']);
            $table->dropColumn(['codigo_activo', 'codigo_activo_base', 'codigo_activo_seq']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['unit_code_base', 'unit_code_last']);
        });
    }
};
