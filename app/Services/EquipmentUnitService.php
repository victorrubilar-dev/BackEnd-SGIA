<?php

namespace App\Services;

use App\Exceptions\InvalidEquipmentUnitStatusTransition;
use App\Models\Cajon;
use App\Models\EquipmentUnit;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\Product;
use App\Models\ScaleModelSupply;
use App\Models\Storeroom;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EquipmentUnitService
{
    /** Código del cajón comodín de cada sala para unidades sin cajón (`looseCajon`). */
    public const LOOSE_CAJON = 'SIN-CAJON';

    public function __construct(
        private readonly StockAlertService $stockAlerts,
        private readonly CodeSequenceService $codes,
    ) {}

    /**
     * Recalcula `quantity`, `quantity_in_repair` y `quantity_written_off` desde las unidades
     * (las `prestado` no suman) y evalúa las alertas de stock. Es la única vía que escribe
     * esos contadores en un producto con unidades.
     */
    public function syncProductCounters(Product $product): Product
    {
        return DB::transaction(function () use ($product) {
            $locked = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();

            $counts = EquipmentUnit::where('product_id', $locked->id)
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');

            $locked->forceFill([
                'quantity' => (int) ($counts[EquipmentUnit::STATUS_AVAILABLE] ?? 0),
                'quantity_in_repair' => (int) ($counts[EquipmentUnit::STATUS_IN_REPAIR] ?? 0),
                'quantity_written_off' => (int) ($counts[EquipmentUnit::STATUS_WRITTEN_OFF] ?? 0),
            ])->save();

            $this->stockAlerts->checkStock($locked);

            // Mantiene sincronizada la instancia del llamador.
            $product->setRawAttributes($locked->getAttributes(), true);

            return $product;
        });
    }

    /**
     * Crea `$count` unidades `disponible`. Un `code` manual solo se acepta en el alta individual.
     *
     * @param  array{cajon_id: int, code?: string|null, serial_number?: string|null, codigo_activo?: string|null, invoice_intake_item_id?: int|null}  $attributes
     * @param  array<int, string|null>  $serialNumbers  series por posición (alta masiva)
     * @return Collection<int, EquipmentUnit>
     */
    public function createUnits(Product $product, int $count, array $attributes, ?int $userId, array $serialNumbers = []): Collection
    {
        if (! $product->hasUnits()) {
            throw ValidationException::withMessages([
                'product_id' => 'Los insumos no tienen unidades; solo equipos y maquetas.',
            ]);
        }

        return DB::transaction(function () use ($product, $count, $attributes, $userId, $serialNumbers) {
            $units = collect();

            for ($i = 0; $i < $count; $i++) {
                $manualCode = $count === 1 ? ($attributes['code'] ?? null) : null;

                $unit = EquipmentUnit::create([
                    'product_id' => $product->id,
                    'cajon_id' => $attributes['cajon_id'],
                    'code' => $manualCode ?: $this->nextCode($product),
                    'invoice_intake_item_id' => $attributes['invoice_intake_item_id'] ?? null,
                    'serial_number' => $count === 1
                        ? ($attributes['serial_number'] ?? ($serialNumbers[0] ?? null))
                        : ($serialNumbers[$i] ?? null),
                    'status' => EquipmentUnit::STATUS_AVAILABLE,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);

                $this->assignAssetCode($unit, $attributes['codigo_activo'] ?? null);
                $units->push($unit);
            }

            $this->syncProductCounters($product);

            return $units;
        });
    }

    /**
     * Cambia el estado validando la máquina de estados. `prestado` solo cambia por préstamos y,
     * con una mantención en curso, el estado solo lo cambia la mantención (REQ-18).
     *
     * @throws InvalidEquipmentUnitStatusTransition|ValidationException
     */
    public function changeStatus(EquipmentUnit $unit, string $to, ?int $userId, bool $fromLoan = false, bool $fromMaintenance = false): EquipmentUnit
    {
        return DB::transaction(function () use ($unit, $to, $userId, $fromLoan, $fromMaintenance) {
            $locked = EquipmentUnit::whereKey($unit->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if (! $fromLoan && ($from === EquipmentUnit::STATUS_ON_LOAN || $to === EquipmentUnit::STATUS_ON_LOAN)) {
                throw ValidationException::withMessages([
                    'status' => 'El estado prestado solo se cambia mediante préstamos.',
                ]);
            }

            if ($from === EquipmentUnit::STATUS_IN_SCALE_MODEL || $to === EquipmentUnit::STATUS_IN_SCALE_MODEL) {
                throw ValidationException::withMessages([
                    'status' => 'El equipo está montado en una maqueta; quítalo de la maqueta para cambiar su estado.',
                ]);
            }

            if ($to === EquipmentUnit::STATUS_WRITTEN_OFF && ($locked->components()->exists() || $locked->supplies()->exists())) {
                throw ValidationException::withMessages([
                    'status' => 'La maqueta tiene equipos o insumos; quítalos antes de darla de baja.',
                ]);
            }

            if (! $fromLoan && ! $fromMaintenance && $locked->maintenanceRecords()->where('status', MaintenanceRecord::STATUS_IN_PROGRESS)->exists()) {
                throw ValidationException::withMessages([
                    'status' => 'La unidad tiene una mantención en curso; finalízala o anúlala para cambiar su estado.',
                ]);
            }

            if (! EquipmentUnitStateMachine::canTransition($from, $to)) {
                throw new InvalidEquipmentUnitStatusTransition($from, $to);
            }

            $locked->forceFill(['status' => $to, 'updated_by' => $userId])->save();
            $this->syncProductCounters(Product::findOrFail($locked->product_id));

            $unit->setRawAttributes($locked->getAttributes(), true);

            return $unit;
        });
    }

    /**
     * Monta unidades de equipo `disponible` en una unidad de maqueta: quedan `en_maqueta`, en el
     * cajón de la maqueta y fuera del stock prestable de su producto.
     *
     * @param  array<int, int>  $unitIds
     */
    public function attachComponents(EquipmentUnit $scaleModel, array $unitIds, ?int $userId): void
    {
        DB::transaction(function () use ($scaleModel, $unitIds, $userId) {
            $parent = $this->lockScaleModel($scaleModel, 'unit_ids');

            $components = EquipmentUnit::with('product')->whereKey($unitIds)->lockForUpdate()->get();

            foreach ($components as $unit) {
                if ($unit->product->type !== Product::TYPE_EQUIPMENT) {
                    throw ValidationException::withMessages(['unit_ids' => "La unidad {$unit->code} no es un equipo."]);
                }

                if ($unit->status !== EquipmentUnit::STATUS_AVAILABLE || $unit->parent_unit_id !== null) {
                    throw ValidationException::withMessages(['unit_ids' => "La unidad {$unit->code} no está disponible."]);
                }
            }

            foreach ($components as $unit) {
                $unit->forceFill([
                    'parent_unit_id' => $parent->id,
                    'status' => EquipmentUnit::STATUS_IN_SCALE_MODEL,
                    'cajon_id' => $parent->cajon_id,
                    'updated_by' => $userId,
                ])->save();
            }

            $components->pluck('product')->unique('id')->each(fn (Product $product) => $this->syncProductCounters($product));
        });
    }

    /**
     * Quita un equipo de la maqueta: vuelve a `disponible` en el cajón de la maqueta.
     */
    public function detachComponent(EquipmentUnit $scaleModel, EquipmentUnit $component, ?int $userId): void
    {
        DB::transaction(function () use ($scaleModel, $component, $userId) {
            $locked = EquipmentUnit::whereKey($component->id)->lockForUpdate()->firstOrFail();

            if ($locked->parent_unit_id !== $scaleModel->id) {
                throw ValidationException::withMessages(['component' => 'La unidad no está montada en esta maqueta.']);
            }

            $locked->forceFill([
                'parent_unit_id' => null,
                'status' => EquipmentUnit::STATUS_AVAILABLE,
                'updated_by' => $userId,
            ])->save();

            $this->syncProductCounters(Product::findOrFail($locked->product_id));
        });
    }

    /**
     * Usa `$quantity` de un insumo activo en una unidad de maqueta: se descuenta de su stock. Si el insumo ya
     * está en la maqueta, suma a esa fila.
     */
    public function attachSupply(EquipmentUnit $scaleModel, int $productId, int $quantity, ?int $userId): ScaleModelSupply
    {
        return DB::transaction(function () use ($scaleModel, $productId, $quantity, $userId) {
            $parent = $this->lockScaleModel($scaleModel, 'product_id');
            $supply = Product::whereKey($productId)->lockForUpdate()->firstOrFail();

            if ($supply->type !== Product::TYPE_SUPPLY || ! $supply->is_active) {
                throw ValidationException::withMessages(['product_id' => "«{$supply->name}» no es un insumo activo."]);
            }

            if ($supply->quantity < $quantity) {
                throw ValidationException::withMessages(['quantity' => "Solo hay {$supply->quantity} de «{$supply->name}» en stock."]);
            }

            $supply->forceFill(['quantity' => $supply->quantity - $quantity, 'updated_by' => $userId])->save();
            $this->stockAlerts->checkStock($supply);

            $row = ScaleModelSupply::where('equipment_unit_id', $parent->id)->where('product_id', $supply->id)
                ->whereNull('removed_at')->lockForUpdate()->first();

            if ($row) {
                $row->forceFill(['quantity' => $row->quantity + $quantity, 'updated_by' => $userId])->save();

                return $row;
            }

            return ScaleModelSupply::create([
                'equipment_unit_id' => $parent->id,
                'product_id' => $supply->id,
                'quantity' => $quantity,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
        });
    }

    /**
     * Quita un insumo de la maqueta. `devuelto`: la cantidad vuelve al stock; `gastado`: se consumió y el stock no
     * cambia. La fila queda con `removed_at` y `removal_outcome` (historial).
     */
    public function detachSupply(EquipmentUnit $scaleModel, ScaleModelSupply $supply, string $outcome, ?int $userId): void
    {
        DB::transaction(function () use ($scaleModel, $supply, $outcome, $userId) {
            $row = ScaleModelSupply::whereKey($supply->id)->lockForUpdate()->firstOrFail();

            if ($row->equipment_unit_id !== $scaleModel->id || $row->removed_at !== null) {
                throw ValidationException::withMessages(['supply' => 'El insumo no está en esta maqueta.']);
            }

            $row->forceFill(['removed_at' => now(), 'removal_outcome' => $outcome, 'updated_by' => $userId])->save();

            if ($outcome === ScaleModelSupply::OUTCOME_RETURNED) {
                $product = Product::whereKey($row->product_id)->lockForUpdate()->firstOrFail();
                $product->forceFill(['quantity' => $product->quantity + $row->quantity, 'updated_by' => $userId])->save();
                $this->stockAlerts->checkStock($product);
            }
        });
    }

    /**
     * Bloquea la unidad de maqueta y valida que pueda recibir equipos o insumos.
     */
    private function lockScaleModel(EquipmentUnit $scaleModel, string $field): EquipmentUnit
    {
        $parent = EquipmentUnit::whereKey($scaleModel->id)->lockForUpdate()->firstOrFail();

        if (Product::whereKey($parent->product_id)->value('type') !== Product::TYPE_SCALE_MODEL) {
            throw ValidationException::withMessages([$field => 'Solo las unidades de maqueta llevan equipos e insumos.']);
        }

        if ($parent->status === EquipmentUnit::STATUS_WRITTEN_OFF) {
            throw ValidationException::withMessages([$field => 'La maqueta está dada de baja.']);
        }

        return $parent;
    }

    /**
     * Genera las unidades de un producto que pasa a gestionarse por unidades
     * (insumo -> equipo/maqueta) a partir de sus contadores.
     */
    public function createUnitsFromCounters(Product $product, ?int $userId): void
    {
        $plan = [
            EquipmentUnit::STATUS_AVAILABLE => (int) $product->quantity,
            EquipmentUnit::STATUS_IN_REPAIR => (int) $product->quantity_in_repair,
            EquipmentUnit::STATUS_WRITTEN_OFF => (int) $product->quantity_written_off,
        ];
        $total = array_sum($plan);
        if ($total === 0) {
            return;
        }

        $cajonId = $product->cajon_id ?? $this->unassignedCajon()->id;

        DB::transaction(function () use ($product, $plan, $cajonId, $userId) {
            // El código de activo del insumo pasa a las unidades.
            $assetCode = $product->codigo_activo;

            foreach ($plan as $status => $count) {
                for ($i = 0; $i < $count; $i++) {
                    $unit = EquipmentUnit::create([
                        'product_id' => $product->id,
                        'cajon_id' => $cajonId,
                        'code' => $this->nextCode($product),
                        'status' => $status,
                        'created_by' => $userId,
                        'updated_by' => $userId,
                    ]);
                    $this->assignAssetCode($unit, $assetCode);
                }
            }
            Product::whereKey($product->id)->update(['codigo_activo' => null]);
            $this->syncProductCounters($product);
        });
    }

    /**
     * Siguiente código de unidad: el número compartido del producto más el sufijo por orden de
     * asignación (`EQP-AP-012456-01`). La fila del producto se bloquea para no repetir sufijos.
     */
    private function nextCode(Product $product): string
    {
        return DB::transaction(function () use ($product) {
            $locked = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            // Las unidades llevan el número del producto si es de sistema (`EQP-AP-000012` → `-01`, `-02`).
            $base = $locked->unit_code_base
                ?: (preg_match(Product::UNIT_BASE_REGEX, (string) $locked->barcode) ? $locked->barcode : $this->codes->forProduct($product));
            $last = (int) $locked->unit_code_last;

            do {
                $code = sprintf('%s-%02d', $base, ++$last);
            } while (EquipmentUnit::where('code', $code)->exists());

            Product::whereKey($locked->id)->toBase()->update(['unit_code_base' => $base, 'unit_code_last' => $last]);

            return $code;
        });
    }

    /**
     * Asigna o borra el código de activo de una unidad. Si otra unidad del producto ya lo tiene,
     * la primera pasa a `-01` y las siguientes reciben `-02`, `-03`… por orden de asignación.
     */
    public function assignAssetCode(EquipmentUnit $unit, ?string $code): void
    {
        DB::transaction(function () use ($unit, $code) {
            Product::whereKey($unit->product_id)->lockForUpdate()->firstOrFail();
            $unit->refresh();

            // Volver a guardar el mismo código (con o sin sufijo) no cambia nada.
            if ($code !== null && ($code === $unit->codigo_activo || $code === $unit->codigo_activo_base)) {
                return;
            }

            if ($code === null) {
                $unit->forceFill(['codigo_activo' => null, 'codigo_activo_base' => null, 'codigo_activo_seq' => null])->save();

                return;
            }

            $siblings = EquipmentUnit::where('product_id', $unit->product_id)
                ->where('codigo_activo_base', $code)
                ->whereKeyNot($unit->id);
            $seq = (int) $siblings->max('codigo_activo_seq') + 1;
            $touched = [$seq > 1 ? sprintf('%s-%02d', $code, $seq) : $code];

            if ($seq > 1) {
                // La que lo tenía sola (sin sufijo) recibe el suyo.
                (clone $siblings)->where('codigo_activo', $code)->get()->each(function (EquipmentUnit $first) use ($code, &$touched) {
                    $first->forceFill(['codigo_activo' => $touched[] = sprintf('%s-%02d', $code, $first->codigo_activo_seq)])->save();
                });
            }

            $unit->forceFill([
                'codigo_activo' => $touched[0],
                'codigo_activo_base' => $code,
                'codigo_activo_seq' => $seq,
            ])->save();

            // Un valor ya sufijado (`AF-9-02`) como base nueva, o un sufijo que choca con él, repetiría el código en el producto.
            $repeated = EquipmentUnit::where('product_id', $unit->product_id)->whereIn('codigo_activo', $touched)->select('codigo_activo')
                ->groupBy('codigo_activo')->havingRaw('count(*) > 1')->exists();

            if ($repeated) {
                throw ValidationException::withMessages(['codigo_activo' => 'Ese código de activo ya lo tiene otra unidad de este equipo.']);
            }
        });
    }

    /**
     * Cajón "SIN-ASIGNAR" de la ubicación "Sin asignar" del pañol por defecto.
     */
    public function unassignedCajon(): Cajon
    {
        $location = Location::firstOrCreate(
            ['nombre' => 'Sin asignar'],
            ['sala' => 'Sin asignar', 'tipo' => Location::TIPO_BODEGA, 'storeroom_id' => Storeroom::default()->id]
        );

        return Cajon::firstOrCreate(['location_id' => $location->id, 'codigo' => 'SIN-ASIGNAR']);
    }

    /**
     * Cajón «SIN-CAJON» de la sala, sin estante: ahí quedan las unidades que se cargaron sin cajón
     * (carga masiva) hasta que se reubiquen.
     */
    public function looseCajon(int $locationId, ?int $userId = null): Cajon
    {
        return Cajon::firstOrCreate(
            ['location_id' => $locationId, 'codigo' => self::LOOSE_CAJON],
            ['descripcion' => 'Unidades cargadas sin cajón; reubícalas en su cajón.', 'created_by' => $userId],
        );
    }

    /**
     * Una unidad con historial (préstamos, mantenciones, informes) o prestada no se borra.
     */
    public function hasHistory(EquipmentUnit $unit): bool
    {
        return $unit->status === EquipmentUnit::STATUS_ON_LOAN
            || $unit->loanItems()->exists()
            || $unit->maintenanceRecords()->exists()
            || $unit->incidentReports()->exists();
    }

    /**
     * Filtros del listado: producto, estado, ubicación, búsqueda y mantención vencida.
     *
     * @param  Builder<EquipmentUnit>  $query
     * @return Builder<EquipmentUnit>
     */
    public function applyFilters(Builder $query, Request $request): Builder
    {
        $query->visibleTo($request->user());

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->integer('product_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('product_type')) {
            $query->whereHas('product', fn ($q) => $q->where('type', $request->string('product_type')));
        }

        if ($request->filled('cajon_id')) {
            $query->where('cajon_id', $request->integer('cajon_id'));
        }

        if ($request->filled('location_id')) {
            $query->whereHas('cajon', fn ($q) => $q->where('location_id', $request->integer('location_id')));
        }

        if ($request->filled('storeroom_id')) {
            $query->inStoreroom($request->integer('storeroom_id'));
        }

        if ($request->filled('search')) {
            $search = '%'.$request->string('search').'%';
            $query->where(fn ($q) => $q->where('code', 'ilike', $search)->orWhere('serial_number', 'ilike', $search)
                ->orWhere('codigo_activo', 'ilike', $search));
        }

        if ($request->boolean('maintenance_due')) {
            $query->whereNotNull('next_maintenance_at')->where('next_maintenance_at', '<=', now()->endOfDay());
        }

        return $query;
    }
}
