<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Insumo usado en una unidad de maqueta. `removed_at` marca que se quitó y `removal_outcome` si volvió al stock
 * o se gastó.
 *
 * @property int $id
 * @property int $equipment_unit_id
 * @property int $product_id
 * @property int $quantity
 * @property Carbon|null $removed_at
 * @property string|null $removal_outcome
 * @property Carbon|null $created_at
 */
class ScaleModelSupply extends Model
{
    public const OUTCOME_RETURNED = 'devuelto';

    public const OUTCOME_CONSUMED = 'gastado';

    public const OUTCOMES = [self::OUTCOME_RETURNED, self::OUTCOME_CONSUMED];

    protected $fillable = [
        'equipment_unit_id',
        'product_id',
        'quantity',
        'removed_at',
        'removal_outcome',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'removed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<EquipmentUnit, $this> */
    public function equipmentUnit(): BelongsTo
    {
        return $this->belongsTo(EquipmentUnit::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
