<?php

use App\Models\Product;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Las unidades llevaban un número distinto al de su producto (`EQP-ISD-000013` con unidades
 * `EQP-ISD-000014-01`). Si el código del producto es de sistema, las unidades pasan a su número
 * (conservan el sufijo); si no (`SGIA-…`), el producto toma el número de sus unidades.
 * Un choque con otro código deja ese producto como estaba. `down()` no restaura los códigos.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->align();
    }

    public function align(): void
    {
        $products = DB::table('products')
            ->whereNotNull('unit_code_base')
            ->whereColumn('unit_code_base', '<>', 'barcode')
            ->get(['id', 'barcode', 'unit_code_base']);

        foreach ($products as $product) {
            if (! preg_match(Product::UNIT_BASE_REGEX, (string) $product->barcode)) {
                if (! DB::table('products')->where('barcode', $product->unit_code_base)->exists()) {
                    DB::table('products')->where('id', $product->id)->update(['barcode' => $product->unit_code_base]);
                }

                continue;
            }

            $codes = DB::table('equipment_units')
                ->where('product_id', $product->id)
                ->where('code', 'like', $product->unit_code_base.'-%')
                ->pluck('code', 'id')
                ->map(fn (string $code) => $product->barcode.substr($code, strlen($product->unit_code_base)));

            if (DB::table('equipment_units')->whereIn('code', $codes->values())->whereNotIn('id', $codes->keys())->exists()) {
                continue;
            }

            DB::transaction(function () use ($product, $codes) {
                foreach ($codes as $id => $code) {
                    DB::table('equipment_units')->where('id', $id)->update(['code' => $code]);
                }
                DB::table('products')->where('id', $product->id)->update(['unit_code_base' => $product->barcode]);
            });
        }
    }

    public function down(): void
    {
        // Los códigos anteriores no se guardan: no hay vuelta atrás.
    }
};
