<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use HasFactory;

    /**
     * Nombre de producto: letras, números y los signos habituales en planillas. `<` y `>` quedan fuera
     * (auditoría de seguridad: el nombre se imprime en etiquetas y documentos).
     */
    public const NAME_REGEX = '/^[\p{L}\p{N}\s\-.,\/()"\'+#%&:;_°ºª×*=\[\]]+$/u';

    public const TYPE_EQUIPMENT = 'equipo';

    public const TYPE_SUPPLY = 'insumo';

    public const TYPE_SCALE_MODEL = 'maqueta';

    public const TYPES = [self::TYPE_EQUIPMENT, self::TYPE_SUPPLY, self::TYPE_SCALE_MODEL];

    public const MAINTENANCE_PRIORITIES = ['A', 'B', 'C'];

    /** Código de sistema de un equipo o maqueta: también es el número de sus unidades (`docs/codigos-unidad.md`). */
    public const UNIT_BASE_REGEX = '/^(EQP|MAQ)-[A-Z]{2,3}-[0-9]{6}$/';

    /** Valores de `operationalStatus()` (y del filtro `estado` de `GET /api/products`). */
    public const OPERATIONAL_STATUSES = ['disponible', 'en_reparacion', 'dado_de_baja', 'sin_stock'];

    protected $attributes = [
        'type' => self::TYPE_EQUIPMENT,
    ];

    protected $fillable = [
        'name',
        'description',
        'brand',
        'model',
        'barcode',
        'type',
        'quantity',
        'quantity_in_repair',
        'quantity_written_off',
        'stock_minimo',
        'supplier_id',
        'cajon_id',
        'location_id',
        'area',
        'category_id',
        'oracle_category_id',
        'master_code',
        'codigo_activo',
        'unit_code_base',
        'unit_code_last',
        'career_id',
        'maintenance_priority',
        'requires_calibration',
        'maintenance_frequency_months',
        'reference_price',
        'photo_url',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'quantity_in_repair' => 'integer',
            'quantity_written_off' => 'integer',
            'stock_minimo' => 'integer',
            'is_active' => 'boolean',
            'requires_calibration' => 'boolean',
            'maintenance_frequency_months' => 'integer',
            'reference_price' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Descripción de categoría del maestro de Oracle (opcional).
     *
     * @return BelongsTo<OracleCategory, $this>
     */
    public function oracleCategory(): BelongsTo
    {
        return $this->belongsTo(OracleCategory::class);
    }

    /** @return BelongsTo<Career, $this> */
    public function career(): BelongsTo
    {
        return $this->belongsTo(Career::class);
    }

    /**
     * Equipos y maquetas se gestionan por unidades; los insumos solo por cantidad.
     */
    public function hasUnits(): bool
    {
        return in_array($this->type, [self::TYPE_EQUIPMENT, self::TYPE_SCALE_MODEL], true);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<Cajon, $this> */
    public function cajon(): BelongsTo
    {
        return $this->belongsTo(Cajon::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return HasMany<EquipmentUnit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(EquipmentUnit::class);
    }

    /** @return HasMany<StockAlert, $this> */
    public function stockAlerts(): HasMany
    {
        return $this->hasMany(StockAlert::class);
    }

    /**
     * Informes de novedades/fallas asociados al equipo (REQ-12, REQ-13).
     *
     * @return HasMany<IncidentReport, $this>
     */
    public function incidentReports(): HasMany
    {
        return $this->hasMany(IncidentReport::class);
    }

    public function isWarningStock(): bool
    {
        return $this->quantity <= ($this->stock_minimo + 5) && $this->quantity > $this->stock_minimo;
    }

    /**
     * Estado operativo resumido: disponible | en_reparacion | dado_de_baja | sin_stock.
     */
    public function operationalStatus(): string
    {
        if (! $this->is_active) {
            return 'dado_de_baja';
        }

        return match (true) {
            $this->quantity > 0 => 'disponible',
            $this->quantity_in_repair > 0 => 'en_reparacion',
            $this->quantity_written_off > 0 => 'dado_de_baja',
            default => 'sin_stock',
        };
    }

    /**
     * Productos con el estado operativo dado, en SQL con la misma regla de `operationalStatus()`.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeWithOperationalStatus(Builder $query, string $status): void
    {
        $active = 'coalesce(products.is_active, false)';
        $stock = 'coalesce(products.quantity, 0) > 0';
        $repair = 'coalesce(products.quantity_in_repair, 0) > 0';
        $writtenOff = 'coalesce(products.quantity_written_off, 0) > 0';

        match ($status) {
            'disponible' => $query->whereRaw("{$active} and {$stock}"),
            'en_reparacion' => $query->whereRaw("{$active} and not {$stock} and {$repair}"),
            'dado_de_baja' => $query->whereRaw("(not {$active} or (not {$stock} and not {$repair} and {$writtenOff}))"),
            'sin_stock' => $query->whereRaw("{$active} and not {$stock} and not {$repair} and not {$writtenOff}"),
            default => $query->whereRaw('false'),
        };
    }

    public function isCriticalStock(): bool
    {
        return $this->quantity <= $this->stock_minimo;
    }

    /**
     * Productos que ve el usuario (`Location::scopeVisibleTo`): sin ubicación, en una ubicación visible o con alguna
     * unidad en una.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if ($user?->loanStoreroomId() === null) {
            return;
        }

        $query->where(fn (Builder $q) => $q->whereNull('location_id')
            ->orWhereHas('location', fn ($location) => $location->visibleTo($user))
            ->orWhereHas('units.cajon.location', fn ($location) => $location->visibleTo($user)));
    }
}
