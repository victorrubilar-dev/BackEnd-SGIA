<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

/**
 * Unidad física de un producto `equipo` o `maqueta`, con código y ubicación propios.
 */
class EquipmentUnit extends Model
{
    use HasFactory;

    public const STATUS_AVAILABLE = 'disponible';

    public const STATUS_ON_LOAN = 'prestado';

    public const STATUS_IN_REPAIR = 'en_reparacion';

    public const STATUS_WRITTEN_OFF = 'dado_de_baja';

    /** Equipo montado dentro de una unidad de maqueta (`parent_unit_id`); no se presta por separado. */
    public const STATUS_IN_SCALE_MODEL = 'en_maqueta';

    public const STATUSES = [
        self::STATUS_AVAILABLE,
        self::STATUS_ON_LOAN,
        self::STATUS_IN_REPAIR,
        self::STATUS_WRITTEN_OFF,
        self::STATUS_IN_SCALE_MODEL,
    ];

    protected $attributes = [
        'status' => self::STATUS_AVAILABLE,
    ];

    protected $fillable = [
        'product_id',
        'parent_unit_id',
        'cajon_id',
        'code',
        'serial_number',
        'codigo_activo',
        'codigo_activo_base',
        'codigo_activo_seq',
        'invoice_intake_item_id',
        'status',
        'last_maintenance_at',
        'next_maintenance_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'last_maintenance_at' => 'datetime',
            'next_maintenance_at' => 'datetime',
            'codigo_activo_seq' => 'integer',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Unidad de maqueta en la que está montado este equipo.
     *
     * @return BelongsTo<EquipmentUnit, $this>
     */
    public function parentUnit(): BelongsTo
    {
        return $this->belongsTo(EquipmentUnit::class, 'parent_unit_id');
    }

    /**
     * Equipos montados en esta unidad de maqueta.
     *
     * @return HasMany<EquipmentUnit, $this>
     */
    public function components(): HasMany
    {
        return $this->hasMany(EquipmentUnit::class, 'parent_unit_id');
    }

    /**
     * Insumos usados en esta unidad de maqueta (los quitados quedan con `removed_at`).
     *
     * @return HasMany<ScaleModelSupply, $this>
     */
    public function supplies(): HasMany
    {
        return $this->hasMany(ScaleModelSupply::class)->whereNull('removed_at');
    }

    /**
     * Todos los insumos que pasaron por la maqueta, también los quitados (hoja de vida).
     *
     * @return HasMany<ScaleModelSupply, $this>
     */
    public function supplyHistory(): HasMany
    {
        return $this->hasMany(ScaleModelSupply::class);
    }

    /** @return BelongsTo<Cajon, $this> */
    public function cajon(): BelongsTo
    {
        return $this->belongsTo(Cajon::class);
    }

    /** Sala del cajón de la unidad (el pañol se alcanza con `location.storeroom`). */
    public function location(): HasOneThrough
    {
        return $this->hasOneThrough(Location::class, Cajon::class, 'id', 'id', 'cajon_id', 'location_id');
    }

    /**
     * Unidades guardadas en un cajón de alguna sala del pañol indicado.
     *
     * @param  Builder<EquipmentUnit>  $query
     */
    public function scopeInStoreroom(Builder $query, int $storeroomId): void
    {
        $query->whereHas('cajon.location', fn (Builder $location) => $location->where('storeroom_id', $storeroomId));
    }

    /**
     * Unidades `disponible` guardadas en el pañol indicado. Es la regla única de disponibilidad
     * por pañol: la usan la validación de préstamos y el listado de productos.
     *
     * @param  Builder<EquipmentUnit>  $query
     */
    public function scopeAvailableInStoreroom(Builder $query, int $storeroomId): void
    {
        $query->where('status', self::STATUS_AVAILABLE)->inStoreroom($storeroomId);
    }

    /** @return HasMany<IncidentReport, $this> */
    public function incidentReports(): HasMany
    {
        return $this->hasMany(IncidentReport::class);
    }

    /**
     * Informe de novedades sin cerrar más reciente: aviso en la devolución del préstamo y vínculo
     * de la mantención que se abre desde ahí.
     *
     * @return HasOne<IncidentReport, $this>
     */
    public function openIncidentReport(): HasOne
    {
        return $this->hasOne(IncidentReport::class)->ofMany(
            ['id' => 'max'],
            fn (Builder $query) => $query->whereNotIn('incident_reports.status', IncidentReport::FINAL_STATUSES),
        );
    }

    /** @return HasMany<MaintenanceRecord, $this> */
    public function maintenanceRecords(): HasMany
    {
        return $this->hasMany(MaintenanceRecord::class);
    }

    /** @return HasMany<MaintenanceDocument, $this> */
    public function maintenanceDocuments(): HasMany
    {
        return $this->hasMany(MaintenanceDocument::class);
    }

    public function loanItems(): BelongsToMany
    {
        return $this->belongsToMany(LoanItem::class, 'loan_item_units')
            ->withPivot(['returned_at', 'return_condition'])
            ->withTimestamps();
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

    /**
     * Los de una ubicación que ve el usuario (`Location::scopeVisibleTo`).
     *
     * @param  Builder<EquipmentUnit>  $query
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        if ($user?->loanStoreroomId() !== null) {
            $query->whereHas('cajon.location', fn (Builder $location) => $location->visibleTo($user));
        }
    }
}
