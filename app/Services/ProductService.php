<?php

namespace App\Services;

use App\Models\Cajon;
use App\Models\Career;
use App\Models\EquipmentUnit;
use App\Models\Location;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductService
{
    public function __construct(
        private readonly StockAlertService $stockAlerts,
        private readonly EquipmentUnitService $units,
        private readonly BarcodeService $barcodes,
        private readonly CodeSequenceService $codes,
    ) {}

    /**
     * Alta de un producto ya validado (formulario y carga masiva): código, ubicación, valores por
     * defecto y, en equipos y maquetas, sus unidades.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<int, string|null>  $serialNumbers
     * @param  array<int, array{codigo_activo?: string|null, component_unit_ids?: array<int, int>, supplies?: array<int, array{product_id: int, quantity: int}>}>  $unitDetails  por posición de la unidad: código de activo propio y, en maquetas, sus equipos e insumos
     *
     * @throws ValidationException
     */
    public function register(array $validated, ?string $description, ?int $userId, array $serialNumbers = [], array $unitDetails = []): Product
    {
        $type = $validated['type'] ?? Product::TYPE_EQUIPMENT;

        // PREFIJO-CARRERA-000001 (INS-IC-000001). Equipo/maqueta: el mismo número que llevan sus unidades
        // (`EQP-AP-000012` → `EQP-AP-000012-01`); sin carrera con código, uno aleatorio.
        if (empty($validated['barcode'])) {
            $validated['barcode'] = $type === Product::TYPE_SUPPLY || Career::whereKey($validated['career_id'] ?? null)->whereNotNull('code')->exists()
                ? $this->codes->forType($type, $validated['career_id'] ?? null)
                : $this->barcodes->generateUniqueCode();
        }

        $validated = $this->resolveLocation($validated, $description, $userId);
        $validated['is_active'] ??= true;
        $validated['stock_minimo'] ??= 5;
        $validated['created_by'] = $userId;
        $validated['updated_by'] = $userId;
        unset($validated['units']);
        // El código de activo va en cada unidad de equipo o maqueta, nunca en el producto.
        $assetCode = $validated['codigo_activo'] ?? null;
        unset($validated['codigo_activo']);

        $createsUnits = $type !== Product::TYPE_SUPPLY && (int) $validated['quantity'] > 0;

        if ($createsUnits && empty($validated['cajon_id'])) {
            throw ValidationException::withMessages([
                'cajon_id' => 'Indica el cajón (cajon_id, o sala y cajon) donde se guardarán las unidades.',
            ]);
        }

        return DB::transaction(function () use ($validated, $createsUnits, $userId, $serialNumbers, $unitDetails, $assetCode) {
            $product = Product::create($validated);

            if ($createsUnits) {
                // Las unidades son la fuente de verdad: recalculan contadores y alertas.
                $created = $this->units->createUnits($product, (int) $validated['quantity'], ['cajon_id' => $validated['cajon_id'], 'codigo_activo' => $assetCode], $userId, $serialNumbers);
                $this->applyUnitDetails($created->values()->all(), $unitDetails, $userId);
            } else {
                $this->stockAlerts->checkStock($product);
            }

            return $product;
        });
    }

    /**
     * Código de activo propio de cada unidad recién creada y, en maquetas, sus equipos e insumos; un error se informa
     * en `units.{i}.…`.
     *
     * @param  array<int, EquipmentUnit>  $units
     * @param  array<int, array{codigo_activo?: string|null, component_unit_ids?: array<int, int>, supplies?: array<int, array{product_id: int, quantity: int}>}>  $parts
     */
    private function applyUnitDetails(array $units, array $parts, ?int $userId): void
    {
        foreach ($units as $i => $unit) {
            if (! empty($parts[$i]['codigo_activo'])) {
                $this->units->assignAssetCode($unit, $parts[$i]['codigo_activo']);
            }

            try {
                if (! empty($parts[$i]['component_unit_ids'])) {
                    $this->units->attachComponents($unit, $parts[$i]['component_unit_ids'], $userId);
                }

                foreach ($parts[$i]['supplies'] ?? [] as $supply) {
                    $this->units->attachSupply($unit, (int) $supply['product_id'], (int) $supply['quantity'], $userId);
                }
            } catch (ValidationException $e) {
                $field = array_key_exists('unit_ids', $e->errors()) ? 'component_unit_ids' : 'supplies';

                throw ValidationException::withMessages([
                    "units.{$i}.{$field}" => 'Maqueta '.($i + 1).': '.collect($e->errors())->flatten()->first(),
                ]);
            }
        }
    }

    /**
     * Aplica los filtros del listado de productos (búsqueda, tipo, área, activo, proveedor, ubicación,
     * stock crítico, categoría Oracle y estado operativo).
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function applyFilters(Builder $query, Request $request): Builder
    {
        // Un pañolero no ve el inventario de otro pañol.
        $query->visibleTo($request->user());

        if ($request->filled('search')) {
            $search = '%'.$request->string('search').'%';
            $query->where(function ($q) use ($search) {
                $q->where('name', 'ilike', $search)
                    ->orWhere('barcode', 'ilike', $search)
                    ->orWhere('master_code', 'ilike', $search)
                    ->orWhere('brand', 'ilike', $search)
                    ->orWhere('model', 'ilike', $search)
                    ->orWhere('codigo_activo', 'ilike', $search)
                    ->orWhereHas('units', fn ($units) => $units->where('codigo_activo', 'ilike', $search)->orWhere('code', 'ilike', $search))
                    ->orWhere('description', 'ilike', $search);
            });
        }

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        if ($request->filled('area')) {
            $query->where('area', $request->string('area'));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->integer('supplier_id'));
        }

        if ($request->filled('cajon_id')) {
            $query->where('cajon_id', $request->integer('cajon_id'));
        }

        if ($request->filled('location_id')) {
            $locationId = $request->integer('location_id');
            $query->where(function ($q) use ($locationId) {
                $q->where('location_id', $locationId)
                    ->orWhereHas('cajon', fn ($cq) => $cq->where('location_id', $locationId));
            });
        }

        // Filtro por ubicación: sala/ubicacion y/o cajón
        if ($request->filled('sala') || $request->filled('cajon')) {
            $query->where(function ($q) use ($request) {
                if ($request->filled('sala')) {
                    $sala = '%'.$request->string('sala').'%';
                    $q->whereHas('location', fn ($lq) => $lq->where('sala', 'ilike', $sala)->orWhere('nombre', 'ilike', $sala))
                        ->orWhereHas('cajon.location', fn ($lq) => $lq->where('sala', 'ilike', $sala)->orWhere('nombre', 'ilike', $sala));
                }
                if ($request->filled('cajon')) {
                    $cajon = '%'.$request->string('cajon').'%';
                    $q->whereHas('cajon', fn ($cq) => $cq->where('codigo', 'ilike', $cajon))
                        ->orWhereHas('location', fn ($lq) => $lq->where('cajon', 'ilike', $cajon));
                }
            });
        }

        if ($request->boolean('critical_only')) {
            $query->whereColumn('quantity', '<=', 'stock_minimo');
        }

        if ($request->filled('oracle_category_id')) {
            $query->where('products.oracle_category_id', $request->integer('oracle_category_id'));
        }

        // Estado operativo (`disponible`, `en_reparacion`, `dado_de_baja`, `sin_stock`), la regla de `Product::operationalStatus()`.
        if ($request->filled('estado')) {
            $query->withOperationalStatus((string) $request->string('estado'));
        }

        return $query;
    }

    /**
     * Traduce `sala` + `cajon` (texto) o `cajon_id` a `location_id` / `cajon_id`
     * y retira de los datos los campos auxiliares.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function resolveLocation(array $validated, ?string $description, ?int $userId): array
    {
        if (! empty($validated['sala']) && ! empty($validated['cajon'])) {
            [$location, $cajon] = $this->findOrCreateSalaCajon($validated['sala'], $validated['cajon'], $description, $userId);
            $validated['location_id'] = $location->id;
            $validated['cajon_id'] = $cajon->id;
        } elseif (! empty($validated['cajon_id'])) {
            $cajon = Cajon::find($validated['cajon_id']);
            if ($cajon) {
                $validated['location_id'] = $cajon->location_id;
            }
        }

        unset($validated['sala'], $validated['cajon'], $validated['descripcion']);

        return $validated;
    }

    /**
     * @return array{0: Location, 1: Cajon}
     */
    public function findOrCreateSalaCajon(string $sala, string $codigo, ?string $description, ?int $userId): array
    {
        $location = Location::firstOrCreate(
            ['nombre' => $sala],
            [
                'sala' => $sala,
                'tipo' => 'sala',
                'descripcion' => $description,
                'created_by' => $userId,
            ]
        );
        $cajon = Cajon::firstOrCreate(
            ['location_id' => $location->id, 'codigo' => $codigo],
            [
                'descripcion' => $description,
                'created_by' => $userId,
            ]
        );

        return [$location, $cajon];
    }

    /**
     * Mueve unidades entre disponible, taller y baja.
     *
     * - send_to_repair: stock -> taller
     * - repaired: taller -> stock
     * - write_off: stock|taller -> baja (según `source`)
     *
     * @throws ValidationException si no hay unidades suficientes en el origen
     */
    public function changeCondition(Product $product, string $action, int $quantity, ?string $source, ?int $userId): Product
    {
        return DB::transaction(function () use ($product, $action, $quantity, $source, $userId) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();

            $from = match ($action) {
                'send_to_repair' => 'quantity',
                'repaired' => 'quantity_in_repair',
                default => $source === 'repair' ? 'quantity_in_repair' : 'quantity',
            };
            $to = match ($action) {
                'send_to_repair' => 'quantity_in_repair',
                'repaired' => 'quantity',
                default => 'quantity_written_off',
            };

            if ($product->{$from} < $quantity) {
                throw ValidationException::withMessages([
                    'quantity' => "Solo hay {$product->{$from}} unidad(es) disponibles en el origen.",
                ]);
            }

            $product->{$from} -= $quantity;
            $product->{$to} += $quantity;
            $product->updated_by = $userId;
            $product->save();

            $this->stockAlerts->checkStock($product);

            return $product;
        });
    }
}
