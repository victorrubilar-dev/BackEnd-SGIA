<?php

namespace Database\Seeders;

use App\Models\Cajon;
use App\Models\Career;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CodeSequenceService;
use App\Services\StockAlertService;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Caso para la defensa: 4 insumos ficticios bajo el stock mínimo (con su alerta) para recorrer el flujo
 * de compras completo. Repetible: cada vez deja el stock bajo otra vez. Las cotizaciones y la factura
 * que calzan con estos productos están en `SGIA/defensa/` (fuera de los repos).
 * Requiere los datos de DemoCasesSeeder (bodega, cajón, carrera AP y Systelec), que también lo llama al final.
 */
class DefensaDemoSeeder extends Seeder
{
    /** nombre => [stock actual, stock mínimo, cantidad a pedir, precio de referencia] */
    public const PRODUCTS = [
        'Sensor ultrasónico de distancia' => [2, 10, 30, 2490],
        'Módulo relé de un canal' => [1, 8, 25, 1890],
        'Cables jumper macho macho' => [0, 6, 20, 1990],
        'Pinza pelacables automática' => [1, 4, 10, 12990],
    ];

    public function run(): void
    {
        $admin = User::where('email', 'admin@sgia.cl')->first();
        $location = Location::where('nombre', 'Bodega de Insumos')->first();
        $cajon = Cajon::where('codigo', 'Estante-I2')->first();
        $career = Career::where('code', 'AP')->first();
        $supplier = Supplier::where('name', 'Systelec Electrónica Limitada')->first();

        if (! $admin || ! $location || ! $cajon || ! $career || ! $supplier) {
            throw new RuntimeException('Faltan los datos de la demo: corre antes DemoCasesSeeder.');
        }

        $category = Category::firstOrCreate(['name' => 'Electrónica']);
        $codes = app(CodeSequenceService::class);
        $alerts = app(StockAlertService::class);

        foreach (self::PRODUCTS as $name => [$stock, $minimum, , $price]) {
            $product = Product::firstOrNew(['name' => $name]);
            if (! $product->exists) {
                $product->fill([
                    'barcode' => $codes->forType(Product::TYPE_SUPPLY, $career->id),
                    'description' => $name, 'type' => Product::TYPE_SUPPLY,
                    'supplier_id' => $supplier->id, 'cajon_id' => $cajon->id, 'location_id' => $location->id,
                    'area' => 'Electrónica', 'category_id' => $category->id, 'career_id' => $career->id,
                    'maintenance_priority' => 'C', 'created_by' => $admin->id,
                ]);
            }
            $product->fill([
                'quantity' => $stock, 'stock_minimo' => $minimum, 'reference_price' => $price,
                'is_active' => true, 'updated_by' => $admin->id,
            ])->save();

            $alerts->checkStock($product->fresh());
        }

        $this->command?->info('Defensa: 4 insumos bajo el stock mínimo ('.implode(', ', array_keys(self::PRODUCTS)).').');
    }
}
